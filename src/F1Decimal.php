<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** Exact decimal text for the F1 v1.10 IznosType and StopaType lexical limits. */
final class F1Decimal
{
    public static function amount(mixed $value): string
    {
        return self::normalize($value,15);
    }

    public static function rate(mixed $value): string
    {
        return self::normalize($value,3);
    }

    private static function normalize(mixed $value,int $digits): string
    {
        if (is_int($value)) {
            $value=(string)$value;
        }
        if (!is_string($value) || strlen($value)>$digits+4
            || preg_match('/\A([+-]?)([0-9]{1,'.$digits.'})(?:\.([0-9]{1,2}))?\z/D',$value,$m)!==1) {
            throw new InvalidArgumentException('F1 iznos ili stopa mora biti egzaktan decimalni tekst ili cijeli broj unutar XSD raspona, bez zaokruživanja.');
        }
        $whole=ltrim($m[2],'0');
        $whole=$whole===''?'0':$whole;
        $fraction=str_pad($m[3]??'',2,'0');
        $sign=$m[1]==='-' && ($whole!=='0' || $fraction!=='00')?'-':'';
        return $sign.$whole.'.'.$fraction;
    }
}
