<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** Bounded fixed-point arithmetic for the positive domestic EUR/S/Z profile. */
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

    /** The supported subset has one category per rate. Zero is never inferred as an exemption. */
    public static function category(int $rate): array
    {
        return match ($rate) {
            0=>['Z','HR:Z'],
            5,13,25=>['S','HR:PDV'.$rate],
            default=>throw new InvalidArgumentException('Nepodržana stopa PDV-a.'),
        };
    }

    public static function vatCents(int $base,int $rate): int
    {
        if (PHP_INT_SIZE<8 || $base<0 || $base>intdiv(PHP_INT_MAX-50,25) || !in_array($rate,[0,5,13,25],true)) {
            throw new InvalidArgumentException('PDV osnovica ili stopa izvan podržanog profila.');
        }
        return intdiv($base*$rate+50,100);
    }
}
