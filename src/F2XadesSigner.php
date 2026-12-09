<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** Strogi RSA profil F2 XAdES-B; ne obavlja PKI revokaciju. */
final class F2XadesSigner
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const XA = 'http://uri.etsi.org/01903/v1.3.2#';
    private const EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const SHA = 'http://www.w3.org/2001/04/xmlenc#sha256';

    private static function node(DOMElement $parent, string $name, ?string $value = null, array $attrs = []): DOMElement
    {
        $el = $parent->ownerDocument->createElementNS(str_starts_with($name,'ds:') ? self::DS : self::XA, $name);
        foreach ($attrs as $k => $v) {
            $el->setAttribute($k, $v);
        }
        if ($value !== null) {
            $el->appendChild($parent->ownerDocument->createTextNode($value));
        }
        return $parent->appendChild($el);
    }

    private static function digest(DOMElement $el): string
    {
        $canonical = $el->C14N(true, false);
        if ($canonical === false) {
            throw new RuntimeException('Kanonikalizacija F2 elementa nije uspjela.');
        }
        return base64_encode(hash('sha256', $canonical, true));
    }

    private static function reference(DOMElement $info, string $uri, string $digest, bool $body, string $refId): void
    {
        $attrs = ['URI'=>$uri];
        if ($body) {
            $attrs['Id'] = $refId;
        } else {
            $attrs['Type'] = 'http://uri.etsi.org/01903#SignedProperties';
        }
        $ref = self::node($info, 'ds:Reference', null, $attrs);
        $transforms = self::node($ref, 'ds:Transforms');
        if ($body) {
            self::node($transforms, 'ds:Transform', null, ['Algorithm'=>self::DS.'enveloped-signature']);
        }
        self::node($transforms, 'ds:Transform', null, ['Algorithm'=>self::EXC]);
        self::node($ref, 'ds:DigestMethod', null, ['Algorithm'=>self::SHA]);
        self::node($ref, 'ds:DigestValue', $digest);
    }

    public static function sign(string $xml, OpenSSLAsymmetricKey $key, string $pem): string
    {
        F1RequestSigner::assertCertificate($key, $pem);
        $doc = SoapEnvelope::wrap($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s','http://schemas.xmlsoap.org/soap/envelope/');
        $xp->registerNamespace('ds',self::DS);
        $root = $xp->query('/s:Envelope/s:Body/*')->item(0);
        $id = $root->getAttributeNS($root->namespaceURI,'id');
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D',$id) || $xp->query('//ds:Signature')->length !== 0) {
            throw new RuntimeException('F2 zahtjev mora imati kvalificirani id i ne smije sadržavati potpis.');
        }
        $suffix = bin2hex(random_bytes(16));
        $sigId = 'sig-'.$suffix;
        $propsId = 'props-'.$suffix;
        $refId = 'ref-'.$suffix;
        $bodyDigest = self::digest($root);
        $sig = self::node($root,'ds:Signature',null,['Id'=>$sigId]);
        $info = self::node($sig,'ds:SignedInfo');
        self::node($info,'ds:CanonicalizationMethod',null,['Algorithm'=>self::EXC]);
        self::node($info,'ds:SignatureMethod',null,['Algorithm'=>'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256']);
        $value = self::node($sig,'ds:SignatureValue');
        if (!openssl_x509_export($pem,$cert,true)) {
            throw new RuntimeException('Izvoz certifikata nije uspio.');
        }
        $encoded = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/','',$cert);
        $der = base64_decode($encoded,true);
        if ($der === false) {
            throw new RuntimeException('Neispravan DER certifikat.');
        }
        self::node(self::node(self::node($sig,'ds:KeyInfo'),'ds:X509Data'),'ds:X509Certificate',$encoded);
        $qual = self::node(self::node($sig,'ds:Object'),'xades:QualifyingProperties',null,['Target'=>'#'.$sigId]);
        $props = self::node($qual,'xades:SignedProperties',null,['Id'=>$propsId]);
        $ss = self::node($props,'xades:SignedSignatureProperties');
        self::node($ss,'xades:SigningTime',gmdate('Y-m-d\TH:i:s\Z'));
        $cd = self::node(self::node(self::node($ss,'xades:SigningCertificateV2'),'xades:Cert'),'xades:CertDigest');
        self::node($cd,'ds:DigestMethod',null,['Algorithm'=>'http://www.w3.org/2001/04/xmlenc#sha512']);
        self::node($cd,'ds:DigestValue',base64_encode(hash('sha512',$der,true)));
        $format = self::node(self::node($props,'xades:SignedDataObjectProperties'),'xades:DataObjectFormat',null,['ObjectReference'=>'#'.$refId]);
        self::node($format,'xades:MimeType','text/xml');
        self::reference($info,'#'.$id,$bodyDigest,true,$refId);
        self::reference($info,'#'.$propsId,self::digest($props),false,$refId);
        $canonical = $info->C14N(true,false);
        if ($canonical === false || !openssl_sign($canonical,$signed,$key,OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('XAdES potpisivanje nije uspjelo.');
        }
        $value->appendChild($doc->createTextNode(base64_encode($signed)));
        $soap = $doc->saveXML();
        F2XadesVerifier::verify($soap,$pem);
        return $soap;
    }
}
