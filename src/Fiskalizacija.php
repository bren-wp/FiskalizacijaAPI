<?php namespace Brendigo\Fiskalizacija;

/**
 *
 * PHP API za fiskalizaciju računa
 *
 * @version 1.0
 * @maintainer Brendigo
 * @project Fiskalizacija
 */

use Exception;

class Fiskalizacija
{

    public $certificate;
    private $security;
    private $url = "https://cis.porezna-uprava.hr:8449/FiskalizacijaService";
    private $privateKeyResource;
    private ?FiscalResponsePolicy $responsePolicy = null;
    private ?LivePkiPolicy $clientPki = null;
    private ?TlsRevocationPolicy $tlsPolicy = null;

    public function setTlsRevocationPolicy(TlsRevocationPolicy $policy): void
    {
        $this->tlsPolicy = $policy;
    }

    public function __construct($path, $pass, $security = 'SSL', $demo = false, array $trustedCisCertificates = [])
    {
        if ($demo == true) {
            $this->url = "https://cistest.apis-it.hr:8449/FiskalizacijaServiceTest";
        }
        $this->setCertificate($path, $pass);
        $this->security              = $security;
        if ($trustedCisCertificates !== []) {
            $this->setTrustedCisCertificates($trustedCisCertificates);
        }
    }

    public function setCertificate($path, $pass)
    {
        $pkcs12 = $this->readCertificateFromDisk($path);
        $certificate = [];
        if (!openssl_pkcs12_read($pkcs12, $certificate, $pass)
            || !isset($certificate['pkey'], $certificate['cert'])) {
            throw new \RuntimeException('Neispravan PKCS#12 certifikat ili lozinka.');
        }
        $key = openssl_pkey_get_private($certificate['pkey']);
        if ($key === false) {
            throw new \RuntimeException('Neispravan privatni ključ.');
        }
        F1RequestSigner::assertCertificate($key, $certificate['cert']);
        // Replace the previous valid credential only after all checks pass.
        $this->certificate = $certificate;
        $this->privateKeyResource = $key;
    }

    public function readCertificateFromDisk($path)
    {
        if (!is_string($path) || $path === '' || str_contains($path, '://')
            || str_contains($path, "\0") || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Certifikat mora biti čitljiva lokalna datoteka.');
        }
        $cert = @file_get_contents($path, false, null, 0, 4 * 1024 * 1024 + 1);
        if ($cert === false || $cert === '' || strlen($cert) > 4 * 1024 * 1024) {
            throw new \RuntimeException('Neispravna veličina PKCS#12 certifikata.');
        }
        return $cert;
    }

    public function getPrivateKey()
    {
        return $this->certificate['pkey'];
    }

    public function signXML($XMLRequest)
    {
        return F1RequestSigner::sign($XMLRequest, $this->privateKeyResource, $this->certificate['cert']);
    }

    public function plainXML($XMLRequest)
    {
        return SoapEnvelope::wrap($XMLRequest)->saveXML();
    }

    /**
     * Certifikati za XML potpis odgovora, ne TLS certifikati.
     * Operator mora odabrati certifikate odgovarajućeg EDUC/PROD okruženja.
     */
    public function setTrustedCisCertificates(array $certificates, ?LivePkiPolicy $livePki = null): void
    {
        $policy = new FiscalResponsePolicy($certificates, null, $livePki);
        $policy->activeCertificates();
        $this->responsePolicy = $policy;
    }

    public function setClientPkiPolicy(LivePkiPolicy $policy): void
    {
        $this->clientPki = $policy;
    }

    protected function createSoapClient(): SoapClient
    {
        return new SoapClient($this->url, $this->security);
    }

    public function sendSoap($payload)
    {
        $context = FiscalResponsePolicy::requestContext($payload);
        if (!array_key_exists('echo', $context)) {
            if ($this->responsePolicy === null) {
                throw new \RuntimeException('Nedostaju pouzdani CIS aplikacijski certifikati. Zahtjev nije poslan.');
            }
            $this->responsePolicy->activeCertificates();
        }
        $client = $this->createSoapClient();
        $client->setResponsePolicy($this->responsePolicy);
        if ($this->clientPki !== null) {
            $client->setClientPki($this->clientPki, $this->certificate['cert']);
        }
        if ($this->tlsPolicy !== null) {
            $client->setTlsRevocationPolicy($this->tlsPolicy);
        }
        $response = $client->send($payload);
        if (array_key_exists('echo', $context)) {
            FiscalResponsePolicy::authenticateEcho($response, $context['echo']);
        } else {
            $response->authenticate($this->responsePolicy, $context);
        }
        return $response;
    }

    public function parseResponse($response, $code = 4, ?string $requestPayload = null)
    {
        $client = $this->createSoapClient();
        $client->setResponsePolicy($this->responsePolicy);
        return $client->parseResponse($response, $code, $requestPayload);
    }

    public function signAndSend($request)
    {
        $serializer = new XMLSerializer($request);
        $xml        = $serializer->toXml();

        return $this->submitXml($xml);
    }

    /**
     * Prima XML poruku bilo koje operacije iz službenog F1 v1.10 ugovora.
     * Echo se ne potpisuje; ostali zahtjevi prolaze validaciju, potpis i autentifikaciju.
     */
    public function submitXml(string $xml): ResponseParser
    {
        $soap = $this->plainXML($xml);
        $context = FiscalResponsePolicy::requestContext($soap);
        F1Operation::assertEndpoint($this->url, $context['operation']);
        F1ContractValidator::validateSoap($soap);
        if (!array_key_exists('echo', $context)) {
            $soap = $this->signXML($xml);
            F1ContractValidator::validateSoap($soap);
        }
        return $this->sendSoap($soap);
    }

    /** Strict local acceptance for a newly issued ordinary invoice, without transmission. */
    public function validateNewInvoiceXml(string $xml): void
    {
        F1InvoiceConsistency::validate($xml, $this->privateKeyResource);
    }

    /** Explicit ordinary-invoice profile; never use for historical or special-profile submissions. */
    public function submitNewInvoiceXml(string $xml): ResponseParser
    {
        $this->validateNewInvoiceXml($xml);
        return $this->submitXml($xml);
    }

    public function certificateInfo()
    {
        return openssl_x509_parse($this->certificate['cert']);
    }

}
