<?php namespace Brendigo\Fiskalizacija;

use Exception;

class SoapClient
{
    protected $url;
    protected $security;
    private ?FiscalResponsePolicy $responsePolicy = null;
    private ?LivePkiPolicy $clientPki = null;
    private ?string $clientCertificate = null;
    private ?TlsRevocationPolicy $tlsPolicy = null;

    public function setTlsRevocationPolicy(TlsRevocationPolicy $policy): void
    {
        $this->tlsPolicy = $policy;
    }

    public function setClientPki(LivePkiPolicy $policy, string $certificate): void
    {
        $this->clientPki = $policy;
        $this->clientCertificate = $certificate;
    }

    public function setResponsePolicy(?FiscalResponsePolicy $policy): void
    {
        $this->responsePolicy = $policy;
    }

    public function __construct($url, $security = "TLS")
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url)
            || str_contains($url, '\\')) {
            throw new \InvalidArgumentException('SOAP servis mora koristiti HTTPS bez korisničkih podataka u URL-u.');
        }
        $this->url      = $url;
        $this->security = $security;
    }

    public function send($payload)
    {
        $context = FiscalResponsePolicy::requestContext($payload);
        F1Operation::assertEndpoint($this->url, $context['operation']);
        if (!array_key_exists('echo', $context)) {
            if ($this->responsePolicy === null) {
                throw new \RuntimeException('Nedostaje pouzdana konfiguracija CIS certifikata.');
            }
            $this->responsePolicy->requireLiveRevocation();
            if ($this->clientPki === null || $this->clientCertificate === null) {
                throw new \RuntimeException('Za F1 slanje obvezna je klijentska OCSP/CRL politika.');
            }
            F1ContractValidator::validateSoap($payload);
            $doc = new \DOMDocument();
            if (!$doc->loadXML($payload, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) {
                throw new \RuntimeException('Neispravan F1 potpisani zahtjev.');
            }
            $xp = new \DOMXPath($doc);
            $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
            $xp->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
            $root = $xp->query('/s:Envelope/s:Body/*')->item(0);
            ResponseSignatureVerifier::verify($root, $this->clientCertificate);
            $embedded = $xp->query('./ds:Signature/ds:KeyInfo/ds:X509Data/ds:X509Certificate', $root);
            if ($embedded->length !== 1 || !openssl_x509_export($this->clientCertificate, $pem)
                || preg_replace('/\s+/', '', $embedded->item(0)->textContent)
                    !== preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem)) {
                throw new \RuntimeException('F1 potpis ne sadrži konfigurirani klijentski certifikat.');
            }
            if ($this->tlsPolicy === null) {
                throw new \RuntimeException('Za F1 slanje obvezna je TLS politika opoziva.');
            }
            $this->clientPki->assertValid($this->clientCertificate);
            $this->responsePolicy->activeCertificates();
        }
        if (!in_array($this->security, ['SSL', 'TLS'], true)) {
            throw new \InvalidArgumentException('Sigurnosni način mora biti SSL ili TLS.');
        }
        F1ContractValidator::validateSoap($payload);
        if ($this->tlsPolicy === null) {
            throw new \RuntimeException('Za F1 mrežni transport obvezna je TLS politika opoziva.');
        }
        $tls = $this->tlsPolicy->prepare();
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Nije moguće inicijalizirati SOAP transport.');
        }
        $response = '';
        $tooLarge = false;

        $options = [
            CURLOPT_URL            => $this->url,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$response, &$tooLarge): int {
                if (strlen($response) + strlen($chunk) > 4 * 1024 * 1024) {
                    $tooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "'.$context['soapAction'].'"']
        ];

        try {
            if (!curl_setopt_array($ch, $options)) {
                throw new \RuntimeException('Nije moguće konfigurirati SOAP transport.');
            }
            $tls->apply($ch);
            $result = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($tooLarge) {
                throw new \RuntimeException('SOAP odgovor prelazi dopuštenu veličinu od 4 MiB.');
            }
            if ($result === false) {
                throw new \RuntimeException('SOAP transport nije uspio.', curl_errno($ch));
            }
            if ($code === 200) {
                F1ContractValidator::validateSoap($response);
            }
            return $this->parseResponse($response, $code, $payload);
        } finally {
            curl_close($ch);
            $tls->close();
        }
    }

    public function addEnvelope($xml)
    {
        return SoapEnvelope::wrap($xml)->saveXML();
    }

    public function parseResponse($response, $code = 4, ?string $requestPayload = null)
    {
        if ($code !== 200) {
            // HTTP failure is not an authenticated fiscal response.
            throw new Exception('SOAP zahtjev nije uspješan.', (int) $code);
        }
        if ($requestPayload === null) {
            throw new \RuntimeException('Za autentifikaciju je potreban izvorni SOAP zahtjev.');
        }
        $context = FiscalResponsePolicy::requestContext($requestPayload);
        $parsed = new ResponseParser($response);
        if (array_key_exists('echo', $context)) {
            FiscalResponsePolicy::authenticateEcho($parsed, $context['echo']);
        } else {
            if ($this->responsePolicy === null) {
                throw new \RuntimeException('Nedostaje pouzdana konfiguracija CIS certifikata.');
            }
            $parsed->authenticate($this->responsePolicy, $context);
        }
        return $parsed;
    }
}
