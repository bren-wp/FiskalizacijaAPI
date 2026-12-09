<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** RSA-SHA256 enveloped XMLDSig, not an XAdES or F2 implementation. */
final class F1RequestSigner
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';

    public static function assertCertificate(OpenSSLAsymmetricKey $key, string $pem): void
    {
        $info = openssl_x509_parse($pem);
        $details = openssl_pkey_get_details($key);
        $now = time();
        if ($info === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < 2048 || !openssl_x509_check_private_key($pem, $key)
            || ($info['validFrom_time_t'] ?? PHP_INT_MAX) > $now
            || ($info['validTo_time_t'] ?? 0) <= $now) {
            throw new RuntimeException('Za potpis je potreban vremenski valjan RSA certifikat s odgovarajućim ključem.');
        }
    }

    private static function append(DOMElement $parent, string $name, ?string $value = null, ?string $algorithm = null): DOMElement
    {
        $doc = $parent->ownerDocument;
        $child = $doc->createElementNS(self::DS, 'ds:'.$name);
        if ($value !== null) {
            $child->appendChild($doc->createTextNode($value));
        }
        if ($algorithm !== null) {
            $child->setAttribute('Algorithm', $algorithm);
        }
        return $parent->appendChild($child);
    }

    public static function sign(string $xml, OpenSSLAsymmetricKey $key, string $pem): string
    {
        self::assertCertificate($key, $pem);
        $doc = SoapEnvelope::wrap($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        $xp->registerNamespace('ds', self::DS);
        $root = $xp->query('/s:Envelope/s:Body/*')->item(0);
        if ($root->namespaceURI !== 'http://www.apis-it.hr/fin/2012/types/f73'
            || F1Operation::forRequest($root->localName)['operation'] === 'echo') {
            throw new RuntimeException('Nepodržana vrsta zahtjeva za XML potpis.');
        }
        $id = $root->getAttribute('Id');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $id)
            || $xp->query('//ds:Signature')->length !== 0) {
            throw new RuntimeException('Zahtjev mora imati valjan Id i ne smije već sadržavati potpis.');
        }
        foreach ($xp->query('//@*[local-name()="Id" or local-name()="ID" or local-name()="id"]') as $attr) {
            if ($attr->value === $id && !($attr->ownerElement->isSameNode($root) && $attr->nodeName === 'Id')) {
                throw new RuntimeException('Duplicirani identifikator XML zahtjeva.');
            }
        }
        $canonical = $root->C14N(true, false);
        if ($canonical === false) {
            throw new RuntimeException('Kanonikalizacija zahtjeva nije uspjela.');
        }
        $sig = self::append($root, 'Signature');
        $info = self::append($sig, 'SignedInfo');
        self::append($info, 'CanonicalizationMethod', null, self::EXC);
        self::append($info, 'SignatureMethod', null, 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $reference = self::append($info, 'Reference');
        $reference->setAttribute('URI', '#'.$id);
        $transforms = self::append($reference, 'Transforms');
        self::append($transforms, 'Transform', null, self::DS.'enveloped-signature');
        self::append($transforms, 'Transform', null, self::EXC);
        self::append($reference, 'DigestMethod', null, 'http://www.w3.org/2001/04/xmlenc#sha256');
        self::append($reference, 'DigestValue', base64_encode(hash('sha256', $canonical, true)));
        $canonicalInfo = $info->C14N(true, false);
        if ($canonicalInfo === false || !openssl_sign($canonicalInfo, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Potpisivanje zahtjeva nije uspjelo.');
        }
        self::append($sig, 'SignatureValue', base64_encode($signature));
        $data = self::append(self::append($sig, 'KeyInfo'), 'X509Data');
        if (!openssl_x509_export($pem, $encodedPem, true)) {
            throw new RuntimeException('Izvoz javnog certifikata nije uspio.');
        }
        self::append($data, 'X509Certificate', preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $encodedPem));
        $serialized = $doc->saveXML();
        $check = new DOMDocument();
        if ($serialized === false || !$check->loadXML($serialized, LIBXML_NONET)) {
            throw new RuntimeException('Serijalizacija potpisanog zahtjeva nije uspjela.');
        }
        $verify = new DOMXPath($check);
        $verify->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        ResponseSignatureVerifier::verify($verify->query('/s:Envelope/s:Body/*')->item(0), $pem);
        return $serialized;
    }
}
