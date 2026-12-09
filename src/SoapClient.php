<?php namespace Brendigo\Fiskalizacija;

use DOMDocument;
use Exception;

class SoapClient
{
    protected $url;
    protected $security;
    private ?FiscalResponsePolicy $responsePolicy = null;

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
            $this->responsePolicy->activeCertificates();
        }
        if (!in_array($this->security, ['SSL', 'TLS'], true)) {
            throw new \InvalidArgumentException('Sigurnosni način mora biti SSL ili TLS.');
        }
        F1ContractValidator::validateSoap($payload);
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
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "'.$context['soapAction'].'"']
        ];

        try {
            if (!curl_setopt_array($ch, $options)) {
                throw new \RuntimeException('Nije moguće konfigurirati SOAP transport.');
            }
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
        }
    }

    public function addEnvelope($xml)
    {
        $XMLRequestDOMDoc = new DOMDocument();
        if (!$XMLRequestDOMDoc->loadXML($xml, LIBXML_NONET) || $XMLRequestDOMDoc->doctype !== null) {
            throw new \InvalidArgumentException('Neispravan XML zahtjev.');
        }

        $envelope = new DOMDocument();

        $envelope->loadXML('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">
            <soapenv:Body></soapenv:Body>
        </soapenv:Envelope>');

        $envelope->encoding = 'UTF-8';
        $envelope->version  = '1.0';
        $XMLRequestType     = $XMLRequestDOMDoc->documentElement->localName;
        $XMLRequestTypeNode = $XMLRequestDOMDoc->getElementsByTagName($XMLRequestType)->item(0);
        $XMLRequestTypeNode = $envelope->importNode($XMLRequestTypeNode, true);

        $envelope->getElementsByTagName('Body')->item(0)->appendChild($XMLRequestTypeNode);
        return $envelope->saveXML();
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
