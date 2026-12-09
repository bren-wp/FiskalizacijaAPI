<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Provjera točno dviju referenci i neovisno konfiguriranog certifikata. */
final class F2XadesVerifier
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const SHA = 'http://www.w3.org/2001/04/xmlenc#sha256';

    private static function require(bool $valid): void
    {
        if (!$valid) {
            throw new RuntimeException('F2 XAdES autentifikacija nije uspjela.');
        }
    }

    private static function one(DOMXPath $xp,string $path,DOMElement $node): DOMElement
    {
        $nodes = $xp->query($path,$node);
        self::require($nodes->length === 1 && $nodes->item(0) instanceof DOMElement);
        return $nodes->item(0);
    }

    private static function alg(DOMElement $node,string $algorithm): void
    {
        self::require($node->getAttribute('Algorithm') === $algorithm && $node->childElementCount === 0 && trim($node->textContent) === '');
    }

    private static function digest(DOMElement $node): string
    {
        $bytes = $node->C14N(true,false);
        self::require($bytes !== false);
        return base64_encode(hash('sha256',$bytes,true));
    }

    private static function reference(DOMXPath $xp,DOMElement $ref,string $uri,bool $body): string
    {
        self::require($ref->getAttribute('URI') === $uri && $ref->childElementCount === 3);
        self::require($ref->getAttribute('Type') === ($body ? '' : 'http://uri.etsi.org/01903#SignedProperties'));
        $ts = self::one($xp,'./ds:Transforms',$ref);
        $nodes = $xp->query('./ds:Transform',$ts);
        self::require($nodes->length === ($body ? 2 : 1) && $ts->childElementCount === $nodes->length);
        if ($body) {
            self::alg($nodes->item(0),self::DS.'enveloped-signature');
        }
        self::alg($nodes->item($nodes->length-1),self::EXC);
        self::alg(self::one($xp,'./ds:DigestMethod',$ref),self::SHA);
        $digest = self::one($xp,'./ds:DigestValue',$ref);
        self::require($digest->childElementCount === 0);
        return $digest->textContent;
    }

    public static function verify(string $soap,string $trustedPem): void
    {
        F2SchemaValidator::validateFiscalSoap($soap);
        $doc = new DOMDocument();
        self::require($doc->loadXML($soap,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && $doc->doctype === null);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s','http://schemas.xmlsoap.org/soap/envelope/');
        $xp->registerNamespace('ds',self::DS);
        $xp->registerNamespace('x','http://uri.etsi.org/01903/v1.3.2#');
        $root = $xp->query('/s:Envelope/s:Body/*')->item(0);
        $id = $root->getAttributeNS($root->namespaceURI,'id');
        self::require(preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D',$id) === 1);
        $ids = [];
        foreach ($xp->query('//@*[local-name()="Id" or local-name()="ID" or local-name()="id"]') as $attr) {
            self::require($attr->value !== '' && !isset($ids[$attr->value]));
            $ids[$attr->value] = true;
        }
        self::require($xp->query('//ds:Signature')->length === 1);
        $sig = self::one($xp,'./ds:Signature',$root);
        self::require($sig->childElementCount === 4 && $sig->getAttribute('Id') !== '');
        $info = self::one($xp,'./ds:SignedInfo',$sig);
        self::require($info->childElementCount === 4);
        self::alg(self::one($xp,'./ds:CanonicalizationMethod',$info),self::EXC);
        self::alg(self::one($xp,'./ds:SignatureMethod',$info),'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $qual = self::one($xp,'./ds:Object/x:QualifyingProperties',$sig);
        self::require($qual->getAttribute('Target') === '#'.$sig->getAttribute('Id') && $qual->childElementCount === 1);
        $props = self::one($xp,'./x:SignedProperties',$qual);
        self::require($props->getAttribute('Id') !== '' && $props->childElementCount === 2);
        $refs = $xp->query('./ds:Reference',$info);
        self::require($refs->length === 2);
        $bodyRef = $refs->item(0);
        $propRef = $refs->item(1);
        $bodyDigest = self::reference($xp,$bodyRef,'#'.$id,true);
        $propDigest = self::reference($xp,$propRef,'#'.$props->getAttribute('Id'),false);
        self::require(hash_equals(self::digest($props),$propDigest));
        $ss = self::one($xp,'./x:SignedSignatureProperties',$props);
        $time = self::one($xp,'./x:SigningTime',$ss)->textContent;
        self::require(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$time) === 1);
        $stamp = strtotime($time);
        $cert = openssl_x509_parse($trustedPem);
        self::require($cert !== false && $stamp !== false && $stamp <= time()+300
            && $stamp >= ($cert['validFrom_time_t'] ?? PHP_INT_MAX) && $stamp < ($cert['validTo_time_t'] ?? 0)
            && time() >= ($cert['validFrom_time_t'] ?? PHP_INT_MAX) && time() < ($cert['validTo_time_t'] ?? 0));
        self::require(openssl_x509_export($trustedPem,$export,true));
        $der = base64_decode(preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/','',$export),true);
        $embedded = self::one($xp,'./ds:KeyInfo/ds:X509Data/ds:X509Certificate',$sig);
        self::require($der !== false && hash_equals($der,base64_decode($embedded->textContent,true) ?: ''));
        $cd = self::one($xp,'./x:SigningCertificateV2/x:Cert/x:CertDigest',$ss);
        self::alg(self::one($xp,'./ds:DigestMethod',$cd),'http://www.w3.org/2001/04/xmlenc#sha512');
        self::require(hash_equals(base64_encode(hash('sha512',$der,true)),self::one($xp,'./ds:DigestValue',$cd)->textContent));
        $format = self::one($xp,'./x:SignedDataObjectProperties/x:DataObjectFormat',$props);
        self::require($bodyRef->getAttribute('Id') !== '' && $format->getAttribute('ObjectReference') === '#'.$bodyRef->getAttribute('Id'));
        self::require(in_array(self::one($xp,'./x:MimeType',$format)->textContent,['text/xml','application/octet-stream'],true));
        $key = openssl_pkey_get_public($trustedPem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        self::require($details !== false && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048);
        $signature = base64_decode(self::one($xp,'./ds:SignatureValue',$sig)->textContent,true);
        $canonical = $info->C14N(true,false);
        self::require($signature !== false && $canonical !== false && openssl_verify($canonical,$signature,$key,OPENSSL_ALGO_SHA256) === 1);
        $root->removeChild($sig);
        self::require(hash_equals(self::digest($root),$bodyDigest));
    }
}
