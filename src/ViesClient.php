<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use RuntimeException;

/** Explicit VIES checkVat call. No automatic network access during UBL generation. */
final class ViesClient
{
    private const URL='https://ec.europa.eu/taxation_customs/vies/services/checkVatService';
    private const SOAP='http://schemas.xmlsoap.org/soap/envelope/';
    private const TYPES='urn:ec.europa.eu:taxud:vies:services:checkVat:types';
    private const MAX_BYTES=65536;

    /**
     * @return array{countryCode:string,vatNumber:string,requestDate:string,valid:bool}
     * Transport or protocol errors throw; they are not negative registration results.
     */
    public function check(string $prefix,string $vatId): array
    {
        EuropeanVatIdentity::assertViesFormat($prefix,$vatId);
        $number=substr($vatId,2);
        // Both components are canonical ASCII validated against a closed format table.
        $xml='<checkVat xmlns="'.self::TYPES.'"><countryCode>'.$prefix.'</countryCode><vatNumber>'.$number.'</vatNumber></checkVat>';
        $request=SoapEnvelope::wrap($xml)->saveXML();
        if (!is_string($request)) {
            throw new RuntimeException('VIES zahtjev nije moguće zapisati.');
        }
        $curl=curl_init(self::URL);
        if ($curl===false) {
            throw new RuntimeException('VIES transport nije dostupan.');
        }
        $body='';
        try {
            if (!curl_setopt_array($curl,[
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>$request,
                CURLOPT_HTTPHEADER=>['Content-Type: text/xml; charset=utf-8','SOAPAction: ""','Accept: text/xml'],
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_CONNECTTIMEOUT=>5,
                CURLOPT_TIMEOUT=>20,
                CURLOPT_PROXY=>'',
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body): int {
                    if (strlen($chunk)>self::MAX_BYTES-strlen($body)) {
                        return 0;
                    }
                    $body.=$chunk;
                    return strlen($chunk);
                },
            ])) {
                throw new RuntimeException('VIES transport nije moguće konfigurirati.');
            }
            $ok=curl_exec($curl);
            if ($ok===false || curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) {
                throw new RuntimeException('VIES provjera nije dostupna ili nije uspjela.');
            }
        } finally {
            curl_close($curl);
        }
        return self::parse($body,$prefix,$number);
    }

    /** Accept only an identity-correlated SOAP response. No registration evidence from local fixtures. */
    private static function parse(string $xml,string $prefix,string $number): array
    {
        if ($xml==='' || strlen($xml)>self::MAX_BYTES || stripos($xml,'<!DOCTYPE')!==false) {
            throw new RuntimeException('Neispravan VIES odgovor.');
        }
        $doc=new DOMDocument();
        if (!$doc->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) || $doc->doctype!==null) {
            throw new RuntimeException('Neispravan VIES XML.');
        }
        $root=$doc->documentElement;
        if ($root===null || $root->localName!=='Envelope' || $root->namespaceURI!==self::SOAP) {
            throw new RuntimeException('Neispravna VIES SOAP omotnica.');
        }
        $body=self::child($root,self::SOAP,'Body');
        $response=self::child($body,self::TYPES,'checkVatResponse');
        if ($root->childElementCount!==1 || $body->childElementCount!==1) {
            throw new RuntimeException('Nepodržana struktura VIES odgovora.');
        }
        $fields=[];
        foreach ($response->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->namespaceURI!==self::TYPES || !in_array($node->localName,['countryCode','vatNumber','requestDate','valid','name','address'],true)
                || array_key_exists($node->localName,$fields) || $node->childElementCount!==0) {
                throw new RuntimeException('Nepodržano ili višestruko VIES polje.');
            }
            $fields[$node->localName]=$node->textContent;
        }
        $date=$fields['requestDate']??'';
        $valid=$fields['valid']??'';
        if (($fields['countryCode']??null)!==$prefix || ($fields['vatNumber']??null)!==$number
            || !in_array($valid,['true','false','1','0'],true)
            || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?:Z|[+-](?:0[0-9]|1[0-3]):[0-5][0-9]|[+-]14:00)?\z/D',$date,$m)
            || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
            throw new RuntimeException('VIES identitet, datum ili status nisu usklađeni.');
        }
        // Name/address are deliberately not returned or persisted.
        return ['countryCode'=>$prefix,'vatNumber'=>$number,'requestDate'=>$date,'valid'=>in_array($valid,['true','1'],true)];
    }

    private static function child(DOMElement $parent,string $namespace,string $name): DOMElement
    {
        $found=null;
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->namespaceURI===$namespace && $node->localName===$name) {
                if ($found!==null) {
                    throw new RuntimeException('Višestruki VIES SOAP element.');
                }
                $found=$node;
            }
        }
        if ($found===null) {
            throw new RuntimeException('Nedostaje VIES SOAP element ili je servis vratio pogrešku.');
        }
        return $found;
    }
}
