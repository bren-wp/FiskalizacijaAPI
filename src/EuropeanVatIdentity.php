<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** Offline format/check-digit validation, never proof of registration or ownership. */
final class EuropeanVatIdentity
{
    /** @return list<string> */
    public static function supportedCountries(): array
    {
        return ['AT','DE','SI'];
    }

    public static function assertGln(string $value): void
    {
        if (!preg_match('/^[0-9]{13}$/D',$value) || $value==='0000000000000') {
            throw new InvalidArgumentException('Neispravan GLN format.');
        }
        $sum=0;
        for ($i=0;$i<12;$i++) {
            $sum+=(int)$value[$i]*($i%2===0?1:3);
        }
        if ((10-$sum%10)%10!==(int)$value[12]) {
            throw new InvalidArgumentException('Neispravna kontrolna znamenka GLN-a.');
        }
    }

    public static function assertVat(string $country,mixed $value): void
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('PDV identifikator mora biti tekst.');
        }
        $valid=match($country) {
            'SI'=>self::slovenian($value),
            'DE'=>self::german($value),
            'AT'=>self::austrian($value),
            default=>false,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Neispravan ili nepodržan PDV identifikator za državu '.$country.'.');
        }
    }

    private static function slovenian(string $value): bool
    {
        if (!preg_match('/^SI[1-9][0-9]{7}$/D',$value)) {
            return false;
        }
        $sum=0;
        for ($i=0;$i<7;$i++) {
            $sum+=(int)$value[$i+2]*(8-$i);
        }
        return $value[9]!=='0' && (11-$sum%11)%10===(int)$value[9];
    }

    private static function german(string $value): bool
    {
        if (!preg_match('/^DE[1-9][0-9]{8}$/D',$value)) {
            return false;
        }
        $product=10;
        for ($i=2;$i<10;$i++) {
            $sum=((int)$value[$i]+$product)%10;
            $product=2*($sum===0?10:$sum)%11;
        }
        return (11-$product)%10===(int)$value[10];
    }

    private static function austrian(string $value): bool
    {
        if (!preg_match('/^ATU[0-9]{8}$/D',$value) || $value==='ATU00000000') {
            return false;
        }
        $sum=4;
        for ($i=0;$i<7;$i++) {
            $digit=(int)$value[$i+3]*($i%2===0?1:2);
            $sum+=intdiv($digit,10)+$digit%10;
        }
        return (10-$sum%10)%10===(int)$value[10];
    }
}
