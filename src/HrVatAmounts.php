<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** Bounded fixed-point arithmetic for the positive domestic EUR/S/Z/E/AE profile. */
final class HrVatAmounts
{
    /** Positive quantities, at most six integral and three fractional digits. */
    public static function quantityMilli(mixed $value): int
    {
        if (is_int($value)) {
            $value=(string)$value;
        }
        if (!is_string($value) || !preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,3}))?$/D',$value,$m)) {
            throw new InvalidArgumentException('Količina mora biti pozitivan decimalni niz ili cijeli broj, do tri decimale.');
        }
        $milli=(int)$m[1]*1000+(int)str_pad($m[2]??'',3,'0');
        if ($milli===0) {
            throw new InvalidArgumentException('Količina mora biti pozitivna.');
        }
        return $milli;
    }

    public static function quantityText(int $milli): string
    {
        if ($milli<1 || $milli>999999999) {
            throw new InvalidArgumentException('Količina izvan podržanog profila.');
        }
        $fraction=$milli%1000;
        return (string)intdiv($milli,1000).($fraction===0?'':'.'.rtrim(str_pad((string)$fraction,3,'0',STR_PAD_LEFT),'0'));
    }

    public static function lineCents(int $milli,int $unitPriceCents): int
    {
        if (PHP_INT_SIZE<8 || $milli<1 || $milli>999999999 || $unitPriceCents<0 || $unitPriceCents>100000000) {
            throw new InvalidArgumentException('Iznos stavke izvan podržanog profila.');
        }
        return intdiv($milli*$unitPriceCents+500,1000);
    }

    /** Zero rate, exemption and reverse charge must never share a tax group. */
    public static function category(int $rate,?string $declared=null): array
    {
        $declared??=$rate===0?'Z':'S';
        if ($declared==='S' && in_array($rate,[5,13,25],true)) {
            return ['S','HR:PDV'.$rate];
        }
        if ($rate===0 && in_array($declared,['Z','E','AE'],true)) {
            return [$declared,'HR:'.$declared];
        }
        throw new InvalidArgumentException('Neispravna ili nepodržana kombinacija kategorije i stope PDV-a.');
    }

    /** Explicit limited VATEX profile; no automatic legal classification. */
    public static function exemption(string $category,mixed $code,mixed $reason): array
    {
        if (in_array($category,['S','Z'],true)) {
            if ($code!==null || $reason!==null) {
                throw new InvalidArgumentException('Kategorija S/Z ne smije sadržavati razlog oslobođenja.');
            }
            return [null,null];
        }
        if (!is_string($code) || !is_string($reason) || trim($reason)==='' || trim($reason)!==$reason
            || strlen($reason)>4096
            || preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]{1,1024}\z/uD',$reason)!==1
            || ($category==='AE' && $code!=='VATEX-EU-AE')
            || ($category==='E' && !preg_match('/^VATEX-EU-132(?:-1[A-Q])?$/D',$code))
            || !in_array($category,['E','AE'],true)) {
            throw new InvalidArgumentException('Nedostaje ili nije podržan VATEX kod i tekst razloga oslobođenja.');
        }
        return [$code,$reason];
    }

    public static function vatCents(int $base,int $rate): int
    {
        if (PHP_INT_SIZE<8 || $base<0 || $base>intdiv(PHP_INT_MAX-50,25) || !in_array($rate,[0,5,13,25],true)) {
            throw new InvalidArgumentException('PDV osnovica ili stopa izvan podržanog profila.');
        }
        return intdiv($base*$rate+50,100);
    }
}
