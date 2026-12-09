<?php namespace Nticaric\Fiskalizacija;

/**
 *
 * PHP API za fiskalizaciju računa
 *
 * @version 1.0
 * @author Nenad Tičarić <nticaric@gmail.com>
 * @project Fiskalizacija
 */

use DOMDocument;
use DOMElement;
use Exception;
use Nticaric\Fiskalizacija\SoapClient;
use Nticaric\Fiskalizacija\XMLSerializer;

class Fiskalizacija
{

    public $certificate;
    private $security;
    private $url = "https://cis.porezna-uprava.hr:8449/FiskalizacijaService";
    private $privateKeyResource;
    private $publicCertificateData;
    private $signedInfoSignature;
    private ?FiscalResponsePolicy $responsePolicy = null;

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
        $res = openssl_pkcs12_read($pkcs12, $certificate, $pass);

        if (false == $res) {
            $errorString = openssl_error_string() ?: 'Neispravan PKCS#12 certifikat.';

            if (strpos($errorString, 'mac verify failure') !== false) {
                throw new \Exception("Wrong password provided for the certificate.", 1);
            }

            throw new \Exception($errorString, 1);
        }
        $key = openssl_pkey_get_private($certificate['pkey']);
        $info = openssl_x509_parse($certificate['cert']);
        if ($key === false || $info === false || !openssl_x509_check_private_key($certificate['cert'], $key)) {
            throw new \RuntimeException('Neispravan certifikat ili privatni ključ.');
        }
        $this->certificate = $certificate;
        $this->privateKeyResource = $key;
        $this->publicCertificateData = $info;
    }

    public function readCertificateFromDisk($path)
    {
        $cert = @file_get_contents($path);
        if (false === $cert) {
            throw new \Exception("Ne mogu procitati certifikat sa lokacije: " .
                $path, 1);
        }
        return $cert;
    }

    public function getPrivateKey()
    {
        return $this->certificate['pkey'];
    }

    public function signXML($XMLRequest)
    {
        $XMLRequestDOMDoc = new DOMDocument();
        if (!$XMLRequestDOMDoc->loadXML($XMLRequest, LIBXML_NONET) || $XMLRequestDOMDoc->doctype !== null) {
            throw new \InvalidArgumentException('Neispravan XML zahtjev.');
        }

        $canonical   = $XMLRequestDOMDoc->C14N(true);
        if ($canonical === false || !$XMLRequestDOMDoc->documentElement->hasAttribute('Id') || $XMLRequestDOMDoc->documentElement->getAttribute('Id') === '') {
            throw new \InvalidArgumentException('Nedostaje identifikator XML zahtjeva.');
        }
        $DigestValue = base64_encode(hash('sha256', $canonical, true));

        $rootElem = $XMLRequestDOMDoc->documentElement;

        $SignatureNode = $rootElem->appendChild(new DOMElement('Signature'));
        $SignatureNode->setAttribute('xmlns', 'http://www.w3.org/2000/09/xmldsig#');

        $SignedInfoNode = $SignatureNode->appendChild(new DOMElement('SignedInfo'));
        $SignedInfoNode->setAttribute('xmlns', 'http://www.w3.org/2000/09/xmldsig#');

        $CanonicalizationMethodNode = $SignedInfoNode->appendChild(new DOMElement('CanonicalizationMethod'));
        $CanonicalizationMethodNode->setAttribute('Algorithm', 'http://www.w3.org/2001/10/xml-exc-c14n#');

        $SignatureMethodNode = $SignedInfoNode->appendChild(new DOMElement('SignatureMethod'));
        $SignatureMethodNode->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');

        $ReferenceNode = $SignedInfoNode->appendChild(new DOMElement('Reference'));
        $ReferenceNode->setAttribute('URI', sprintf('#%s', $XMLRequestDOMDoc->documentElement->getAttribute('Id')));

        $TransformsNode = $ReferenceNode->appendChild(new DOMElement('Transforms'));

        $Transform1Node = $TransformsNode->appendChild(new DOMElement('Transform'));
        $Transform1Node->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature');

        $Transform2Node = $TransformsNode->appendChild(new DOMElement('Transform'));
        $Transform2Node->setAttribute('Algorithm', 'http://www.w3.org/2001/10/xml-exc-c14n#');

        $DigestMethodNode = $ReferenceNode->appendChild(new DOMElement('DigestMethod'));
        $DigestMethodNode->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmlenc#sha256');

        $ReferenceNode->appendChild(new DOMElement('DigestValue', $DigestValue));

        $SignedInfoNode = $XMLRequestDOMDoc->getElementsByTagName('SignedInfo')->item(0);

        $X509Issuer       = $this->publicCertificateData['issuer'];
        $X509IssuerName   = sprintf('CN=%s, O=%s, C=%s', $X509Issuer['CN'], $X509Issuer['O'], $X509Issuer['C']);
        $X509IssuerSerial = $this->publicCertificateData['serialNumber'];

        $publicCertificatePureString = str_replace('-----BEGIN CERTIFICATE-----', '', $this->certificate['cert']);
        $publicCertificatePureString = str_replace('-----END CERTIFICATE-----', '', $publicCertificatePureString);

        $this->signedInfoSignature = null;

        if (!openssl_sign($SignedInfoNode->C14N(true), $this->signedInfoSignature, $this->privateKeyResource, OPENSSL_ALGO_SHA256)) {
            throw new Exception('Unable to sign the request');
        }

        $SignatureNode      = $XMLRequestDOMDoc->getElementsByTagName('Signature')->item(0);
        $SignatureValueNode = new DOMElement('SignatureValue', base64_encode($this->signedInfoSignature));
        $SignatureNode->appendChild($SignatureValueNode);

        $KeyInfoNode = $SignatureNode->appendChild(new DOMElement('KeyInfo'));

        $X509DataNode        = $KeyInfoNode->appendChild(new DOMElement('X509Data'));
        $X509CertificateNode = new DOMElement('X509Certificate', $publicCertificatePureString);
        $X509DataNode->appendChild($X509CertificateNode);

        $X509IssuerSerialNode = $X509DataNode->appendChild(new DOMElement('X509IssuerSerial'));

        $X509IssuerNameNode = new DOMElement('X509IssuerName', $X509IssuerName);
        $X509IssuerSerialNode->appendChild($X509IssuerNameNode);

        $X509SerialNumberNode = new DOMElement('X509SerialNumber', $X509IssuerSerial);
        $X509IssuerSerialNode->appendChild($X509SerialNumberNode);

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

    public function plainXML($XMLRequest)
    {
        $XMLRequestDOMDoc = new DOMDocument();
        if (!$XMLRequestDOMDoc->loadXML($XMLRequest, LIBXML_NONET) || $XMLRequestDOMDoc->doctype !== null) {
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

    /**
     * Certifikati za XML potpis odgovora, ne TLS certifikati.
     * Operator mora odabrati certifikate odgovarajućeg EDUC/PROD okruženja.
     */
    public function setTrustedCisCertificates(array $certificates): void
    {
        $policy = new FiscalResponsePolicy($certificates);
        $policy->activeCertificates();
        $this->responsePolicy = $policy;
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
        $response = $this->createSoapClient()->send($payload);
        if (array_key_exists('echo', $context)) {
            FiscalResponsePolicy::authenticateEcho($response, $context['echo']);
        } else {
            $this->responsePolicy->authenticate($response, $context);
        }
        return $response;
    }

    public function parseResponse($response, $code = 4)
    {
        if ($code === 200) {
            return $response;
        } else {
            $DOMResponse = new DOMDocument();
            if (!$DOMResponse->loadXML($response, LIBXML_NONET) || $DOMResponse->doctype !== null) {
                throw new Exception('Neispravan SOAP odgovor.', $code);
            }

            $SifraGreske  = $DOMResponse->getElementsByTagName('SifraGreske')->item(0);
            $PorukaGreske = $DOMResponse->getElementsByTagName('PorukaGreske')->item(0);

            if ($SifraGreske && $PorukaGreske) {
                throw new Exception(sprintf('%s: %s', $SifraGreske->nodeValue, $PorukaGreske->nodeValue));
            } else {
                throw new Exception('SOAP zahtjev nije uspješan.', $code);
            }
        }

    }

    public function signAndSend($request)
    {
        $serializer = new XMLSerializer($request);
        $xml        = $serializer->toXml();

        $soapMessage = $this->signXML($xml);

        return $this->sendSoap($soapMessage);
    }

    public function certificateInfo()
    {
        return openssl_x509_parse($this->certificate['cert']);
    }

}
