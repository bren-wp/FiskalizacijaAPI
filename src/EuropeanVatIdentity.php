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
        return ['AT','BE','DE','DK','EE','FI','LU','PL','PT','SI'];
    }

    /** VIES prefixes, not necessarily ISO address country codes (EL, XI). */
    private const VIES_FORMATS=[
        'AT'=>'U[0-9]{8}','BE'=>'[0-9]{10}','BG'=>'[0-9]{9,10}',
        'CY'=>'[0-9]{8}[A-Z]','CZ'=>'[0-9]{8,10}','DE'=>'[0-9]{9}',
        'DK'=>'[0-9]{8}','EE'=>'[0-9]{9}','EL'=>'[0-9]{9}',
        'ES'=>'(?:[A-Z][0-9]{7}[A-Z0-9]|[0-9]{8}[A-Z])',
        'FI'=>'[0-9]{8}','FR'=>'[A-HJ-NP-Z0-9]{2}[0-9]{9}',
        'HR'=>'[0-9]{11}','HU'=>'[0-9]{8}',
        'IE'=>'(?:[0-9]{7}[A-Z]{1,2}|[0-9][A-Z][0-9]{5}[A-Z])',
        'IT'=>'[0-9]{11}','LT'=>'(?:[0-9]{9}|[0-9]{12})',
        'LU'=>'[0-9]{8}','LV'=>'[0-9]{11}','MT'=>'[0-9]{8}',
        'NL'=>'[0-9]{9}B[0-9]{2}','PL'=>'[0-9]{10}','PT'=>'[0-9]{9}',
        'RO'=>'[0-9]{2,10}','SE'=>'[0-9]{12}','SI'=>'[0-9]{8}',
        'SK'=>'[0-9]{10}','XI'=>'(?:[0-9]{9}|[0-9]{12})',
    ];

    /** @return list<string> */
    public static function viesPrefixes(): array
    {
        return array_keys(self::VIES_FORMATS);
    }

    /** Syntax screening only, intentionally separate from supported UBL/checksum profiles. */
    public static function assertViesFormat(string $prefix,mixed $value): void
    {
        $pattern=self::VIES_FORMATS[$prefix]??null;
        if ($pattern===null || !is_string($value) || strlen($value)>16
            || preg_match('/\A'.$prefix.'(?:'.$pattern.')\z/D',$value)!==1) {
            throw new InvalidArgumentException('Neispravan ili nepodržan VIES format.');
        }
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
            'BE'=>self::belgian($value),
            'DK'=>self::weightedVat($value,'DK',[2,7,6,5,4,3,2,1],11),
            'EE'=>self::weightedVat($value,'EE',[3,7,1,3,7,1,3,7,1],10),
            'FI'=>self::weightedVat($value,'FI',[7,9,10,5,8,4,2,1],11),
            'LU'=>self::luxembourg($value),
            'PL'=>self::polish($value),
            'PT'=>self::portuguese($value),
            default=>false,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Neispravan ili nepodržan PDV identifikator za državu '.$country.'.');
        }
    }

    /** Exact ASCII digits and weighted check; no implicit normalization. */
    private static function weightedVat(string $value,string $prefix,array $weights,int $modulus): bool
    {
        $number=substr($value,2);
        if (!str_starts_with($value,$prefix) || strlen($number)!==count($weights)
            || preg_match('/^[0-9]+$/D',$number)!==1 || trim($number,'0')===''
            || ($prefix!=='FI' && $number[0]==='0')) {
            return false;
        }
        return self::weightedSum($number,$weights)%$modulus===0;
    }

    private static function weightedSum(string $number,array $weights): int
    {
        $sum=0;
        foreach ($weights as $index=>$weight) {
            $sum+=(int)$number[$index]*$weight;
        }
        return $sum;
    }

    private static function belgian(string $value): bool
    {
        return preg_match('/^BE[01][0-9]{9}$/D',$value)===1
            && substr($value,2,8)!=='00000000'
            && 97-(int)substr($value,2,8)%97===(int)substr($value,-2);
    }

    private static function luxembourg(string $value): bool
    {
        return preg_match('/^LU[0-9]{8}$/D',$value)===1
            && substr($value,2,6)!=='000000'
            && (int)substr($value,2,6)%89===(int)substr($value,-2);
    }

    private static function polish(string $value): bool
    {
        return preg_match('/^PL[0-9]{10}$/D',$value)===1
            && substr($value,2,9)!=='000000000'
            && self::weightedSum(substr($value,2),[6,5,7,2,3,4,5,6,7])%11===(int)$value[11];
    }

    private static function portuguese(string $value): bool
    {
        if (preg_match('/^PT[1-9][0-9]{8}$/D',$value)!==1) {
            return false;
        }
        $remainder=self::weightedSum(substr($value,2),[9,8,7,6,5,4,3,2])%11;
        return ($remainder<2?0:11-$remainder)===(int)$value[10];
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
