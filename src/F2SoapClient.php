<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** Synchronous F2 transport. No retries; uncertain outcomes require reconciliation. */
final class F2SoapClient
{
    public const EDUC = 'https://cistest.apis-it.hr:8509/FiskalizacijaServiceEprod';
    public const PROD = 'https://cis.porezna-uprava.hr:8509/FiskalizacijaService';
    private const FIS = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eFiskalizacija';
    private const REPORT = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
    private const OPS = [
        'EvidentirajERacunZahtjev'=>self::FIS,
        'EvidentirajNaplatuZahtjev'=>self::REPORT,
        'EvidentirajOdbijanjeZahtjev'=>self::REPORT,
        'EvidentirajIsporukuZaKojuNijeIzdanERacunZahtjev'=>self::REPORT,
        'OvlastenjaFiskalizacijeZahtjev'=>self::REPORT,
    ];
    private string $endpoint;
    private string $environment;

    public function __construct(private FiscalResponsePolicy $trustedCertificates, string $environment = 'EDUC', bool $enableProduction = false, private ?F2ReplayJournal $journal = null, private ?CertificateRevocationPolicy $clientRevocation = null, private ?LivePkiPolicy $clientPki = null, private ?TlsRevocationPolicy $tlsPolicy = null)
    {
        $this->environment = $environment;
        if ($environment === 'EDUC') {
            $this->endpoint = self::EDUC;
        } elseif ($environment === 'PROD' && $enableProduction) {
            $this->endpoint = self::PROD;
        } else {
            throw new RuntimeException('Nepodržano ili izričito nedopušteno F2 okruženje.');
        }
    }

    private static function body(string $soap): DOMElement
    {
        $doc = new DOMDocument();
        if (strlen($soap) > 16*1024*1024 || !$doc->loadXML($soap,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) || $doc->doctype !== null) {
            throw new RuntimeException('Neispravna F2 SOAP poruka.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s','http://schemas.xmlsoap.org/soap/envelope/');
        $nodes = $xp->query('/s:Envelope/s:Body/*');
        if ($nodes->length !== 1 || $xp->query('/s:Envelope/s:Body')->length !== 1) {
            throw new RuntimeException('Nejednoznačna F2 SOAP poruka.');
        }
        return $nodes->item(0);
    }

    public static function requestContext(string $soap): array
    {
        $root = self::body($soap);
        if ((self::OPS[$root->localName] ?? null) !== $root->namespaceURI) {
            throw new RuntimeException('Nepodržana F2 operacija.');
        }
        return ['namespace'=>$root->namespaceURI,'response'=>substr($root->localName,0,-7).'Odgovor',
            'localId'=>$root->getAttributeNS($root->namespaceURI,'id')];
    }

    /** Signs and validates without transmitting; caller can durably journal the exact XML. */
    public static function prepare(string $xml, OpenSSLAsymmetricKey $key, string $certificate): string
    {
        self::requestContext(SoapEnvelope::wrap($xml)->saveXML());
        return F2XadesSigner::sign($xml,$key,$certificate);
    }

    /** The caller must supply its trusted client cert and retain request bytes before calling. */
    public function sendPrepared(string $soap, string $clientCertificate): array
    {
        F2XadesVerifier::verify($soap,$clientCertificate);
        $context = self::requestContext($soap);
        if ($this->journal === null) {
            throw new RuntimeException('Za mrežno slanje potreban je trajni F2 dnevnik.');
        }
        $this->trustedCertificates->requireLiveRevocation();
        if ($this->clientPki === null) {
            throw new RuntimeException('Za F2 mrežno slanje obvezna je klijentska OCSP/CRL politika.');
        }
        if ($this->tlsPolicy===null) {
            throw new RuntimeException('Za F2 mrežno slanje obvezna je TLS politika opoziva.');
        }
        $this->clientRevocation?->assertValid($clientCertificate);
        $this->clientPki->assertValid($clientCertificate);
        $this->trustedCertificates->activeCertificates();
        $tls=$this->tlsPolicy->prepare();
        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('F2 transport nije dostupan.');
        }
        $response = '';
        $tooLarge = false;
        try {
            if (!curl_setopt_array($ch, [
                CURLOPT_URL=>$this->endpoint, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$soap,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'',
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
                CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>60, CURLOPT_RETURNTRANSFER=>false,
                CURLOPT_HTTPHEADER=>['Content-Type: text/xml; charset=utf-8','SOAPAction: ""','Expect:'],
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$response,&$tooLarge): int {
                    if (strlen($response)+strlen($chunk)>16*1024*1024) {
                        $tooLarge=true;
                        return 0;
                    }
                    $response.=$chunk;
                    return strlen($chunk);
                },
            ])) {
                throw new RuntimeException('F2 transport nije konfiguriran.');
            }
            $tls->apply($ch);
            $this->journal->begin($this->environment,$context['localId'],$soap);
            $ok = curl_exec($ch);
            if ($ok === false || $tooLarge || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) {
                throw new RuntimeException('F2 ishod nije potvrđen; ne ponavljajte zahtjev automatski.');
            }
            $this->journal->recordResponse($this->environment,$context['localId'],$response);
            $result=$this->authenticateResponse($response,$context);
            $this->journal->complete($this->environment,$context['localId'],$result);
            return $result;
        } finally {
            curl_close($ch);
            $tls->close();
        }
    }

    /** No business success is inferred from HTTP status alone. */
    public function authenticateResponse(string $response,array $context): array
    {
        $root = self::body($response);
        if ($root->namespaceURI !== $context['namespace'] || $root->localName !== $context['response']) {
            throw new RuntimeException('Neočekivana F2 vrsta odgovora.');
        }
        $verified = false;
        foreach ($this->trustedCertificates->activeCertificates() as $pem) {
            try {
                F2XadesVerifier::verify($response,$pem);
                $verified = true;
                break;
            } catch (RuntimeException $e) {
                // Only independently configured certificates are considered.
            }
        }
        if (!$verified) {
            throw new RuntimeException('F2 odgovor nije autentificiran; ishod nije potvrđen.');
        }
        $xp = new DOMXPath($root->ownerDocument);
        $xp->registerNamespace('f',$root->namespaceURI);
        if ($this->journal !== null) {
            $stamp = $xp->evaluate('string(./f:datumVrijemeSlanja)',$root);
            // The official wire time has no offset; interpret it in Croatian local time.
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u',$stamp,new \DateTimeZone('Europe/Zagreb'));
            if ($date === false || abs(time()-$date->getTimestamp())>300) {
                throw new RuntimeException('F2 odgovor izvan lokalnog vremenskog prozora od 5 minuta.');
            }
            $this->journal->claim($this->environment,'response',$root->getAttributeNS($root->namespaceURI,'id'));
        }
        $result = ['localId'=>$context['localId'],'responseXml'=>$response];
        if ($root->localName === 'OvlastenjaFiskalizacijeOdgovor') {
            $oibs = [];
            foreach ($xp->query('./f:ovlasteniOib',$root) as $node) {
                $oibs[] = $node->textContent;
            }
            return $result+['authorizedOibs'=>$oibs];
        }
        $status = trim($xp->evaluate('string(./f:Odgovor/f:prihvacenZahtjev)',$root));
        $errors = $xp->query('./f:Odgovor/f:greska',$root);
        $accepted = in_array($status,['true','1'],true);
        if (($accepted && $errors->length !== 0) || (!$accepted && $errors->length !== 1)) {
            throw new RuntimeException('Nedosljedan autentificirani F2 odgovor.');
        }
        // idZahtjeva is generated by CIS, not an echo of the client XML id.
        $serverId = $xp->evaluate('string(./f:Odgovor/f:idZahtjeva)',$root);
        if ($this->journal !== null) {
            $this->journal->claim($this->environment,'server-id',strtolower($serverId));
        }
        return $result+['serverRequestId'=>$serverId,
            'accepted'=>$accepted,'errorCode'=>$xp->evaluate('string(./f:Odgovor/f:greska/f:sifra)',$root)];
    }
}
