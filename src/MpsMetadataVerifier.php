<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use DateTimeImmutable;
use DateTimeZone;

/** Restricted, pinned SHA-256 MPS profile from appendix 2 of specification v1.3. */
final class MpsMetadataVerifier
{
    private const SMP='http://docs.oasis-open.org/bdxr/ns/SMP/2016/05';
    private const DS='http://www.w3.org/2000/09/xmldsig#';
    private const C14N='http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('MPS metapodaci nisu autentificirani ili nisu u podržanom profilu.');
        }
    }

    private static function one(DOMXPath $xp,DOMElement $from,string $path): DOMElement
    {
        $nodes=$xp->query($path,$from);
        self::check($nodes!==false && $nodes->length===1 && $nodes->item(0) instanceof DOMElement);
        return $nodes->item(0);
    }

    private static function value(DOMElement $node): string
    {
        self::check($node->childElementCount===0 && trim($node->textContent)!=='');
        return trim($node->textContent);
    }

    private static function alg(DOMElement $node,string $algorithm): void
    {
        self::check($node->getAttribute('Algorithm')===$algorithm && $node->childElementCount===0 && trim($node->textContent)==='');
    }

    private static function pem(DOMElement $node): string
    {
        $der=base64_decode(preg_replace('/\s+/','',self::value($node)),true);
        self::check($der!==false && strlen($der)>0 && strlen($der)<=65536);
        $pem="-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der),64,"\n")."-----END CERTIFICATE-----\n";
        self::check(openssl_x509_read($pem)!==false);
        return $pem;
    }

    private static function date(string $value): int
    {
        self::check(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D',$value)===1);
        $date=new DateTimeImmutable($value,new DateTimeZone('Europe/Zagreb'));
        $errors=DateTimeImmutable::getLastErrors();
        self::check($errors===false || ($errors['warning_count']===0 && $errors['error_count']===0));
        return $date->getTimestamp();
    }

    /** Returns signed metadata; it never sends an invoice or follows a redirect. */
    public static function verify(string $xml,string $scheme,string $identifier,string $document,FiscalResponsePolicy $trusted,?CertificateRevocationPolicy $endpointPolicy=null): array
    {
        self::check($xml!=='' && strlen($xml)<=2*1024*1024);
        $doc=new DOMDocument();
        self::check($doc->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) && $doc->doctype===null);
        $root=$doc->documentElement;
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('m',self::SMP);
        $xp->registerNamespace('ds',self::DS);
        $xp->registerNamespace('hr','http://porezna-uprava.hr/mps/extension');
        self::check($root->namespaceURI===self::SMP && $root->localName==='SignedServiceMetadata'
            && $root->childElementCount===2 && $xp->query('//processing-instruction()')->length===0
            && $xp->query('//ds:Signature')->length===1);
        $sig=self::one($xp,$root,'./ds:Signature');
        $info=self::one($xp,$sig,'./ds:SignedInfo');
        self::check($sig->childElementCount===3 && $info->childElementCount===3);
        self::alg(self::one($xp,$info,'./ds:CanonicalizationMethod'),self::C14N);
        self::alg(self::one($xp,$info,'./ds:SignatureMethod'),'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $ref=self::one($xp,$info,'./ds:Reference');
        self::check($ref->hasAttribute('URI') && $ref->getAttribute('URI')==='' && $ref->childElementCount===3);
        $transforms=self::one($xp,$ref,'./ds:Transforms');
        self::check($transforms->childElementCount===1);
        self::alg(self::one($xp,$transforms,'./ds:Transform'),self::DS.'enveloped-signature');
        self::alg(self::one($xp,$ref,'./ds:DigestMethod'),'http://www.w3.org/2001/04/xmlenc#sha256');
        $digest=self::value(self::one($xp,$ref,'./ds:DigestValue'));
        $pem=self::pem(self::one($xp,$sig,'./ds:KeyInfo/ds:X509Data/ds:X509Certificate'));
        $fingerprint=openssl_x509_fingerprint($pem,'sha256');
        self::check(is_string($fingerprint));
        $trustedPem=null;
        foreach ($trusted->activeCertificates() as $candidate) {
            if (openssl_x509_fingerprint($candidate,'sha256')===$fingerprint) {
                $trustedPem=$candidate;
                break;
            }
        }
        self::check($trustedPem!==null);
        $signed=base64_decode(self::value(self::one($xp,$sig,'./ds:SignatureValue')),true);
        $canonical=$info->C14N(false,false);
        self::check($signed!==false && $canonical!==false && openssl_verify($canonical,$signed,$trustedPem,OPENSSL_ALGO_SHA256)===1);
        $root->removeChild($sig);
        $canonical=$doc->C14N(false,false);
        self::check($canonical!==false && hash_equals(base64_encode(hash('sha256',$canonical,true)),$digest));
        $metadata=self::one($xp,$root,'./m:ServiceMetadata');
        self::check($metadata->childElementCount===1);
        $service=self::one($xp,$metadata,'./m:ServiceInformation');
        $participant=self::one($xp,$service,'./m:ParticipantIdentifier');
        $type=self::one($xp,$service,'./m:DocumentIdentifier');
        self::check($participant->getAttribute('scheme')==='iso6523-actorid-upis'
            && self::value($participant)===AmsDiscovery::participant($scheme,$identifier)
            && $type->getAttribute('scheme')==='busdox-docid-qns'
            && self::value($type)===AmsDiscovery::documentIdentifier($document));
        $extension=self::one($xp,$service,'./m:Extension[m:ExtensionID="eRacunParticipantData"]/hr:HRMPS');
        $oib=self::value(self::one($xp,$extension,'./hr:ParticipantOIB'));
        $access=self::value(self::one($xp,$extension,'./hr:AccessPointOIB'));
        self::check(preg_match('/^[0-9]{11}$/D',$oib)===1 && preg_match('/^[0-9]{11}$/D',$access)===1
            && ($scheme!=='9934' || $identifier===$oib));
        $process=self::one($xp,$service,'./m:ProcessList/m:Process[m:ProcessIdentifier[@scheme="cenbii-procid-ubl"]="urn:fdc:eracun.hr:poacc:en16931:any"]');
        $endpoints=[];
        foreach ($xp->query('./m:ServiceEndpointList/m:Endpoint[@transportProfile="eracun-transport-as4-v1_0"]',$process) as $endpoint) {
            $start=$xp->query('./m:ServiceActivationDate',$endpoint);
            $end=$xp->query('./m:ServiceExpirationDate',$endpoint);
            self::check($start->length<=1 && $end->length<=1);
            if (($start->length && self::date(self::value($start->item(0)))>time())
                || ($end->length && self::date(self::value($end->item(0)))<=time())) {
                continue;
            }
            $url=self::value(self::one($xp,$endpoint,'./m:EndpointURI'));
            AmsDiscovery::assertBase($url);
            $cert=self::pem(self::one($xp,$endpoint,'./m:Certificate'));
            $dates=openssl_x509_parse($cert);
            self::check($dates!==false && $dates['validFrom_time_t']<=time() && $dates['validTo_time_t']>time());
            $required=self::value(self::one($xp,$endpoint,'./m:RequireBusinessLevelSignature'));
            self::check(in_array($required,['true','false','1','0'],true));
            $endpoints[]=['url'=>$url,'certificatePem'=>$cert,'requiresBusinessSignature'=>in_array($required,['true','1'],true)];
        }
        self::check(count($endpoints)===1);
        if ($endpointPolicy!==null) {
            $endpointPolicy->assertValid($endpoints[0]['certificatePem']);
        }
        return ['participantOib'=>$oib,'accessPointOib'=>$access,'signerSha256'=>$fingerprint]+$endpoints[0];
    }
}
