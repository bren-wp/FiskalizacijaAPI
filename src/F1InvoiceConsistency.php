<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMElement;
use DOMXPath;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** Explicit strict local profile, not a universal CIS tax calculation. */
final class F1InvoiceConsistency
{
    private const NS='http://www.apis-it.hr/fin/2012/types/f73';

    private static function cents(string $value): int
    {
        if (PHP_INT_SIZE<8) {
            throw new RuntimeException('Strogi F1 profil zahtijeva 64-bitni PHP.');
        }
        // 15 integral digits + 2 fractional digits fit in a signed 64-bit integer.
        return (int)str_replace('.','',F1Decimal::amount($value));
    }

    private static function add(int $a,int $b): int
    {
        if (($b>0 && $a>PHP_INT_MAX-$b) || ($b<0 && $a<PHP_INT_MIN-$b)) {
            throw new RuntimeException('Prekoračen raspon zbroja F1 iznosa.');
        }
        return $a+$b;
    }

    private static function read(DOMXPath $xp,DOMElement $node,string $path,bool $optional=false): ?string
    {
        $nodes=$xp->query($path,$node);
        if ($optional && $nodes->length===0) {
            return null;
        }
        if ($nodes->length!==1 || $nodes->item(0)->childElementCount!==0) {
            throw new RuntimeException('Nejednoznačan podatak F1 računa.');
        }
        return $nodes->item(0)->textContent;
    }

    public static function validate(string $xml,OpenSSLAsymmetricKey $key): void
    {
        $doc=SoapEnvelope::wrap($xml);
        F1ContractValidator::validateSoap($doc->saveXML());
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('s','http://schemas.xmlsoap.org/soap/envelope/');
        $xp->registerNamespace('f',self::NS);
        $nodes=$xp->query('/s:Envelope/s:Body/f:RacunZahtjev/f:Racun');
        if ($nodes->length!==1) {
            throw new RuntimeException('Strogi profil vrijedi samo za novi RacunZahtjev.');
        }
        $bill=$nodes->item(0);
        if (!in_array(self::read($xp,$bill,'f:NakDost'),['false','0'],true)
            || $xp->query('f:IznosMarza|f:Pnp|f:OstaliPor|f:ParagonBrRac|f:SpecNamj',$bill)->length!==0) {
            throw new RuntimeException('Posebni ili povijesni račun nije dio strogog običnog F1 profila.');
        }
        EuropeanVatIdentity::assertOib(self::read($xp,$bill,'f:Oib'));
        EuropeanVatIdentity::assertOib(self::read($xp,$bill,'f:OibOper'));
        $recipient=self::read($xp,$bill,'f:OibPrimateljaRacuna',true);
        if ($recipient!==null) {
            EuropeanVatIdentity::assertOib($recipient);
            if (!in_array(self::read($xp,$bill,'f:NacinPlac'),['G','K'],true)) {
                throw new RuntimeException('OIB primatelja u strogom profilu zahtijeva gotovinu ili karticu.');
            }
        }
        $taxes=$xp->query('f:Pdv/f:Porez',$bill);
        if ($taxes->length>0 && !in_array(self::read($xp,$bill,'f:USustPdv'),['true','1'],true)) {
            throw new RuntimeException('PDV nije dopušten izvan sustava PDV-a u strogom profilu.');
        }
        $sum=0;
        $rates=['5.00'=>500,'13.00'=>1300,'25.00'=>2500];
        $seen=[];
        foreach ($taxes as $tax) {
            $rate=F1Decimal::rate(self::read($xp,$tax,'f:Stopa'));
            if (!isset($rates[$rate]) || isset($seen[$rate])) {
                throw new RuntimeException('Nepodržana ili ponovljena stopa PDV-a u strogom profilu.');
            }
            $seen[$rate]=true;
            $base=self::cents(self::read($xp,$tax,'f:Osnovica'));
            $amount=self::cents(self::read($xp,$tax,'f:Iznos'));
            $abs=abs($base);
            // Split the product so even the maximum XSD amount cannot overflow.
            $expected=intdiv($abs,10000)*$rates[$rate]+intdiv(($abs%10000)*$rates[$rate]+5000,10000);
            if ($amount!==($base<0?-$expected:$expected)) {
                throw new RuntimeException('Iznos PDV-a nije jednak zaokruženom iznosu na dostavljenoj osnovici.');
            }
            $sum=self::add(self::add($sum,$base),$amount);
        }
        foreach ($xp->query('f:IznosOslobPdv|f:IznosNePodlOpor|f:Naknade/f:Naknada/f:IznosN',$bill) as $amount) {
            $sum=self::add($sum,self::cents($amount->textContent));
        }
        $total=self::read($xp,$bill,'f:IznosUkupno');
        if ($sum!==self::cents($total)) {
            throw new RuntimeException('Ukupan iznos ne odgovara zbroju strogog F1 profila.');
        }
        $expected=F1Zki::generate($key,self::read($xp,$bill,'f:Oib'),self::read($xp,$bill,'f:DatVrijeme'),
            self::read($xp,$bill,'f:BrRac/f:BrOznRac'),self::read($xp,$bill,'f:BrRac/f:OznPosPr'),
            self::read($xp,$bill,'f:BrRac/f:OznNapUr'),$total);
        if (!hash_equals($expected,self::read($xp,$bill,'f:ZastKod'))) {
            throw new RuntimeException('ZKI ne odgovara podacima novog računa i klijentskom ključu.');
        }
    }
}
