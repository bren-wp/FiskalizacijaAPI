<?php
declare(strict_types=1);

namespace Nticaric\Fiskalizacija;

use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Strogi profil RSA-SHA256 / exclusive C14N za potpis jednog F1 odgovora.
 * Pouzdani javni ključ mora biti pribavljen neovisno o SOAP poruci.
 */
final class ResponseSignatureVerifier
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';

    public static function verify(DOMElement $message, string $trustedPem): void
    {
        $xp = new DOMXPath($message->ownerDocument);
        $xp->registerNamespace('ds', self::DS);
        $id = $message->getAttribute('Id');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $id)) {
            throw new RuntimeException('Nedostaje jednoznačan identifikator potpisane poruke.');
        }
        foreach ($xp->query('//@*[local-name()="Id" or local-name()="ID" or local-name()="id"]') as $attr) {
            if ($attr->value === $id && !($attr->ownerElement->isSameNode($message) && $attr->nodeName === 'Id')) {
                throw new RuntimeException('Duplicirani identifikator XML potpisa.');
            }
        }
        if ($xp->query('//ds:Signature')->length !== 1) {
            throw new RuntimeException('Očekuje se točno jedan XML potpis.');
        }
        $sig = self::one($xp, './ds:Signature', $message);
        $info = self::one($xp, './ds:SignedInfo', $sig);
        $value = self::one($xp, './ds:SignatureValue', $sig);
        self::algorithm(self::one($xp, './ds:CanonicalizationMethod', $info), self::EXC);
        self::algorithm(self::one($xp, './ds:SignatureMethod', $info), 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $ref = self::one($xp, './ds:Reference', $info);
        if ($ref->getAttribute('URI') !== '#'.$id) {
            throw new RuntimeException('Potpis ne referencira tijelo fiskalnog odgovora.');
        }
        $transforms = self::one($xp, './ds:Transforms', $ref);
        $nodes = $xp->query('./*', $transforms);
        if ($nodes->length !== 2) {
            throw new RuntimeException('Nedopuštene transformacije potpisa.');
        }
        self::algorithm($nodes->item(0), self::DS.'enveloped-signature', 'Transform');
        self::algorithm($nodes->item(1), self::EXC, 'Transform');
        self::algorithm(self::one($xp, './ds:DigestMethod', $ref), 'http://www.w3.org/2001/04/xmlenc#sha256');
        $digest = self::one($xp, './ds:DigestValue', $ref);
        if ($xp->query('./*', $info)->length !== 3 || $xp->query('./*', $ref)->length !== 3
            || $xp->query('./*', $digest)->length !== 0 || $xp->query('./*', $value)->length !== 0) {
            throw new RuntimeException('Nedopuštena struktura XML potpisa.');
        }
        $key = openssl_pkey_get_public($trustedPem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
            throw new RuntimeException('Nije konfiguriran pouzdani RSA javni ključ.');
        }
        $canonicalInfo = $info->C14N(true, false);
        $signature = base64_decode($value->textContent, true);
        if ($canonicalInfo === false || $signature === false
            || openssl_verify($canonicalInfo, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Kriptografska provjera XML potpisa nije uspjela.');
        }
        // Canonicalize in the original namespace context, excluding only the verified signature.
        $next = $sig->nextSibling;
        $message->removeChild($sig);
        try {
            $canonical = $message->C14N(true, false);
        } finally {
            $message->insertBefore($sig, $next);
        }
        $expected = base64_decode($digest->textContent, true);
        if ($canonical === false || $expected === false || !hash_equals(hash('sha256', $canonical, true), $expected)) {
            throw new RuntimeException('Sadržaj fiskalnog odgovora ne odgovara potpisanom sažetku.');
        }
    }

    private static function one(DOMXPath $xp, string $query, DOMElement $parent): DOMElement
    {
        $nodes = $xp->query($query, $parent);
        if ($nodes->length !== 1 || !($nodes->item(0) instanceof DOMElement)) {
            throw new RuntimeException('Neispravna struktura XML potpisa.');
        }
        return $nodes->item(0);
    }

    private static function algorithm(DOMElement $node, string $expected, ?string $name = null): void
    {
        if ($node->namespaceURI !== self::DS || ($name !== null && $node->localName !== $name)
            || $node->getAttribute('Algorithm') !== $expected || $node->childElementCount !== 0
            || trim($node->textContent) !== '') {
            throw new RuntimeException('Nepodržani algoritam ili parametri XML potpisa.');
        }
    }
}
