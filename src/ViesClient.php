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
        return self::parse($this->send(self::requestXml($prefix,$number)),$prefix,$number);
    }

    /** Explicit consultation request; caller must own or be authorised to use requester VAT ID. */
    public function checkApprox(string $prefix,string $vatId,string $requesterPrefix,string $requesterVatId): array
    {
        EuropeanVatIdentity::assertViesFormat($prefix,$vatId);
        EuropeanVatIdentity::assertViesFormat($requesterPrefix,$requesterVatId);
        $number=substr($vatId,2);
        $xml=self::requestXml($prefix,$number,$requesterPrefix,substr($requesterVatId,2));
        return self::parse($this->send($xml),$prefix,$number,true);
    }

    private static function requestXml(string $prefix,string $number,?string $requesterPrefix=null,?string $requesterNumber=null): string
    {
        // Only canonical ASCII values from the format registry reach this private method.
        $operation=$requesterPrefix===null?'checkVat':'checkVatApprox';
        $xml='<'.$operation.' xmlns="'.self::TYPES.'"><countryCode>'.$prefix.'</countryCode><vatNumber>'.$number.'</vatNumber>';
        if ($requesterPrefix!==null) {
            $xml.='<requesterCountryCode>'.$requesterPrefix.'</requesterCountryCode><requesterVatNumber>'.$requesterNumber.'</requesterVatNumber>';
        }
        return $xml.'</'.$operation.'>';
    }

    private function send(string $xml): string
    {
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
        return $body;
    }

    /** Accept only an identity-correlated SOAP response. No registration evidence from local fixtures. */
    private static function parse(string $xml,string $prefix,string $number,bool $approx=false): array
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
        $response=self::child($body,self::TYPES,$approx?'checkVatApproxResponse':'checkVatResponse');
        if ($root->childElementCount!==1 || $body->childElementCount!==1) {
            throw new RuntimeException('Nepodržana struktura VIES odgovora.');
        }
        $fields=[];
        $allowed=['countryCode','vatNumber','requestDate','valid'];
        $allowed=array_merge($allowed,$approx?['traderName','traderCompanyType','traderAddress','traderStreet','traderPostcode','traderCity',
            'traderNameMatch','traderCompanyTypeMatch','traderStreetMatch','traderPostcodeMatch','traderCityMatch','requestIdentifier']:['name','address']);
        foreach ($response->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->namespaceURI!==self::TYPES || !in_array($node->localName,$allowed,true)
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
        $result=['countryCode'=>$prefix,'vatNumber'=>$number,'requestDate'=>$date,'valid'=>in_array($valid,['true','1'],true)];
        if ($approx) {
            foreach (['traderNameMatch','traderCompanyTypeMatch','traderStreetMatch','traderPostcodeMatch','traderCityMatch'] as $field) {
                if (isset($fields[$field]) && !in_array($fields[$field],['1','2','3'],true)) {
                    throw new RuntimeException('Nepodržan VIES status podudaranja.');
                }
            }
            $identifier=$fields['requestIdentifier']??null;
            if (!is_string($identifier) || strlen($identifier)>256 || preg_match('/\A[\x21-\x7E]*\z/D',$identifier)!==1) {
                throw new RuntimeException('Neispravan VIES identifikator konzultacije.');
            }
            if ($result['valid'] && $identifier==='') {
                throw new RuntimeException('VIES nije vratio identifikator konzultacije za valjani rezultat.');
            }
            $result['requestIdentifier']=$identifier===''?null:$identifier;
        }
        return $result;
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
