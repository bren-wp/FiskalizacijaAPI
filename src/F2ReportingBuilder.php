<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;

/** Strukturirani eReporting zahtjevi. Ne šalje ih automatski. */
final class F2ReportingBuilder
{
    private const NS = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
    private const BASE = ['brojDokumenta','datumIzdavanja','oibPorezniBrojIzdavatelja','oibPorezniBrojPrimatelja'];

    public static function payments(array $records,string $id,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        return self::batch('EvidentirajNaplatuZahtjev','Naplata',array_merge(self::BASE,['datumNaplate','naplaceniIznos','nacinPlacanja']),$records,$id,$key,$certificate);
    }

    public static function rejections(array $records,string $id,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        return self::batch('EvidentirajOdbijanjeZahtjev','Odbijanje',array_merge(self::BASE,['datumOdbijanja','vrstaRazlogaOdbijanja','razlogOdbijanja']),$records,$id,$key,$certificate);
    }

    public static function authorizations(?string $oib,string $id,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        $root = self::root('OvlastenjaFiskalizacijeZahtjev',$id);
        if ($oib !== null) {
            self::oib($oib);
            self::element($root,'oib',$oib);
        }
        return F2SoapClient::prepare($root->ownerDocument->saveXML(),$key,$certificate);
    }

    private static function root(string $name,string $id): DOMElement
    {
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D',$id)) {
            throw new InvalidArgumentException('Neispravan lokalni identifikator zahtjeva.');
        }
        $doc = new DOMDocument('1.0','UTF-8');
        $root = $doc->appendChild($doc->createElementNS(self::NS,'f:'.$name));
        $root->setAttributeNS(self::NS,'f:id',$id);
        $header = $root->appendChild($doc->createElementNS(self::NS,'f:Zaglavlje'));
        $now = new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb'));
        self::element($header,'datumVrijemeSlanja',$now->format('Y-m-d\TH:i:s').'.'.substr($now->format('u'),0,4));
        return $root;
    }

    private static function element(DOMElement $parent,string $name,string $value): void
    {
        $el = $parent->ownerDocument->createElementNS(self::NS,'f:'.$name);
        $el->appendChild($parent->ownerDocument->createTextNode($value));
        $parent->appendChild($el);
    }

    private static function oib(string $value): void
    {
        if (!preg_match('/^[0-9]{11}$/D',$value)) {
            throw new InvalidArgumentException('OIB mora sadržavati 11 znamenki.');
        }
        $a=10;
        for ($i=0;$i<10;$i++) {
            $a=($a+(int)$value[$i])%10;
            $a=($a===0?10:$a)*2%11;
        }
        if ((11-$a)%10 !== (int)$value[10]) {
            throw new InvalidArgumentException('Kontrolna znamenka OIB-a nije valjana.');
        }
    }

    /** Local input checks mirror the pinned eReporting XSD before DOM creation and signing. */
    private static function validateField(string $field,mixed $value): void
    {
        if (!is_string($value) || trim($value)==='' || strlen($value)>4096
            || preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+\z/uD',$value)!==1) {
            throw new InvalidArgumentException('Neispravno izvještajno polje: '.$field);
        }
        if (str_starts_with($field,'oib')) {
            self::oib($value);
        }
        if (in_array($field,['datumIzdavanja','datumNaplate','datumOdbijanja'],true)) {
            if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$value,$parts)
                || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])
                || strcmp($value,'2100-01-01')>0
                || ($field==='datumIzdavanja' && strcmp($value,'2026-01-01')<0)) {
                throw new InvalidArgumentException('Neispravan izvještajni datum: '.$field);
            }
        }
        if ($field==='naplaceniIznos' && !preg_match('/^[0-9]{1,18}\.[0-9]{2}$/D',$value)) {
            throw new InvalidArgumentException('Naplaćeni iznos mora biti nenegativan decimalni niz s dvije decimale.');
        }
        if (($field==='nacinPlacanja' && !in_array($value,['T','O','Z'],true))
            || ($field==='vrstaRazlogaOdbijanja' && !in_array($value,['N','U','O'],true))) {
            throw new InvalidArgumentException('Nepodržana izvještajna šifra: '.$field);
        }
        $maxLength=match ($field) {
            'brojDokumenta'=>100,
            'razlogOdbijanja'=>1024,
            default=>null,
        };
        if ($maxLength!==null && preg_match('/\A.{1,'.$maxLength.'}\z/usD',$value)!==1) {
            throw new InvalidArgumentException('Prekoračena duljina izvještajnog polja: '.$field);
        }
    }

    private static function batch(string $operation,string $type,array $fields,array $records,string $id,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        if (!array_is_list($records) || count($records)<1 || count($records)>100) {
            throw new InvalidArgumentException('Dopušteno je od 1 do 100 zapisa.');
        }
        // Validate the entire batch before allocating XML nodes or signing.
        foreach ($records as $record) {
            if (!is_array($record) || count($record)!==count($fields) || array_diff($fields,array_keys($record))) {
                throw new InvalidArgumentException('Nepotpuna ili nepodržana struktura izvještajnog zapisa.');
            }
            foreach ($fields as $field) {
                self::validateField($field,$record[$field]);
            }
        }
        $root = self::root($operation,$id);
        foreach ($records as $record) {
            $node=$root->appendChild($root->ownerDocument->createElementNS(self::NS,'f:'.$type));
            foreach ($fields as $field) {
                self::element($node,$field,$record[$field]);
            }
        }
        return F2SoapClient::prepare($root->ownerDocument->saveXML(),$key,$certificate);
    }
}
