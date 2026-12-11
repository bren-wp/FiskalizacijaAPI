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

    public const MAX_DOCUMENT_CENTS=99999999999999;

    public static function lineCents(int $milli,int $unitPriceCents,int $baseMilli=1000): int
    {
        if (PHP_INT_SIZE<8 || $milli<1 || $milli>999999999 || $unitPriceCents<0 || $unitPriceCents>100000000 || $baseMilli<1 || $baseMilli>999999999) {
            throw new InvalidArgumentException('Iznos stavke izvan podržanog profila.');
        }
        // The bounded product is below 10^17 on 64-bit PHP; no float or intermediate rounding.
        $cents=intdiv($milli*$unitPriceCents+intdiv($baseMilli,2),$baseMilli);
        if ($cents>self::MAX_DOCUMENT_CENTS) {
            throw new InvalidArgumentException('Iznos stavke prekoračuje podržani novčani profil.');
        }
        return $cents;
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
            || !in_array($category,['E','AE'],true)) {
            throw new InvalidArgumentException('Nedostaje ili nije podržan VATEX kod i tekst razloga oslobođenja.');
        }
        HrVatex::assertDomestic($category,$code);
        return [$code,$reason];
    }

    /** Separate UBL-only out-of-scope profile; zero here is an arithmetic sentinel, not a VAT rate. */
    public static function outOfScope(mixed $code,mixed $reason): array
    {
        if ($code!=='VATEX-EU-O' || !is_string($reason) || trim($reason)==='' || trim($reason)!==$reason
            || strlen($reason)>4096
            || preg_match('/\A[\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]{1,1024}\z/uD',$reason)!==1) {
            throw new InvalidArgumentException('Kategorija O zahtijeva VATEX-EU-O i valjan tekst razloga.');
        }
        return [$code,$reason];
    }

    /** Cross-border UBL categories must not activate the domestic F2 profile. */
    public static function crossBorder(string $category,int $rate,mixed $code,mixed $reason): array
    {
        $expected=match($category) {
            'K'=>'VATEX-EU-IC',
            'G'=>'VATEX-EU-G',
            default=>null,
        };
        if ($expected===null || $rate!==0 || $code!==$expected || !is_string($reason)
            || trim($reason)==='' || trim($reason)!==$reason || strlen($reason)>4096
            || preg_match('/\A[\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]{1,1024}\z/uD',$reason)!==1) {
            throw new InvalidArgumentException('K/G profil zahtijeva stopu 0 i odgovarajući VATEX kod i tekst.');
        }
        return [$code,$reason];
    }

    /** Positive adjustment; UBL-only profiles require explicit context. */
    public static function adjustment(int $amount,int $rate,string $category,bool $charge,mixed $reason,mixed $code=null,bool $ublOutOfScope=false,?string $ublCrossBorder=null): void
    {
        if ($ublCrossBorder!==null) {
            if ($ublOutOfScope || !in_array($ublCrossBorder,['K','G'],true) || $category!==$ublCrossBorder || $rate!==0) {
                throw new InvalidArgumentException('Neispravna prekogranična prilagodba.');
            }
        } elseif ($ublOutOfScope) {
            if ($category!=='O' || $rate!==0) {
                throw new InvalidArgumentException('Neispravna prilagodba zasebnog O profila.');
            }
        } else {
            self::category($rate,$category);
        }
        if ($amount<1 || $amount>self::MAX_DOCUMENT_CENTS
            || !is_string($reason) || trim($reason)==='' || trim($reason)!==$reason || strlen($reason)>4096
            || preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]{1,1024}\z/uD',$reason)!==1
            || ($code!==null && ($charge || !in_array($code,['64','95','100','102','103','104','105','106','109','98'],true)))) {
            throw new InvalidArgumentException('Neispravan ili nepodržan popust/trošak dokumenta.');
        }
    }

    /** Percentage in basis points (1 = 0.01%), with a single half-up rounding. */
    public static function percentageBasisPoints(mixed $value): int
    {
        if (is_int($value)) {
            $value=(string)$value;
        }
        if (!is_string($value) || !preg_match('/^([0-9]{1,3})(?:\.([0-9]{1,2}))?$/D',$value,$m)) {
            throw new InvalidArgumentException('Postotak mora biti decimalni niz ili cijeli broj do dvije decimale.');
        }
        $points=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        if ($points<1 || $points>10000) {
            throw new InvalidArgumentException('Postotak izvan raspona 0,01–100.');
        }
        return $points;
    }

    public static function percentageCents(int $base,int $points): int
    {
        if (PHP_INT_SIZE<8 || $base<1 || $base>self::MAX_DOCUMENT_CENTS || $points<1 || $points>10000) {
            throw new InvalidArgumentException('Osnovica ili postotak izvan podržanog profila.');
        }
        return intdiv($base*$points+5000,10000);
    }

    public static function percentageText(int $points): string
    {
        if ($points<1 || $points>10000) {
            throw new InvalidArgumentException('Postotak izvan podržanog profila.');
        }
        return intdiv($points,100).'.'.str_pad((string)($points%100),2,'0',STR_PAD_LEFT);
    }

    public static function adjustedBase(int $base,int $allowance,int $charge): int
    {
        if ($base<0 || $base>self::MAX_DOCUMENT_CENTS || $allowance<0 || $allowance>$base
            || $charge<0 || $charge>self::MAX_DOCUMENT_CENTS-($base-$allowance)) {
            throw new InvalidArgumentException('Popust ili trošak prekoračuje poreznu osnovicu.');
        }
        return $base-$allowance+$charge;
    }

    public static function vatCents(int $base,int $rate): int
    {
        if (PHP_INT_SIZE<8 || $base<0 || $base>intdiv(PHP_INT_MAX-50,25) || !in_array($rate,[0,5,13,25],true)) {
            throw new InvalidArgumentException('PDV osnovica ili stopa izvan podržanog profila.');
        }
        return intdiv($base*$rate+50,100);
    }
}
