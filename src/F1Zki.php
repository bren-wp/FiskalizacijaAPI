<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** F1 technical specification v2.7, chapter 12; not an XMLDSig signature. */
final class F1Zki
{
    public static function generate(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total): string
    {
        return self::calculate($key,$oib,$date,$number,$premises,$device,$total,OPENSSL_ALGO_SHA256);
    }

    /** Explicit historical reconstruction only; do not use for newly issued invoices. */
    public static function reconstructHistoricalSha1(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total): string
    {
        return self::calculate($key,$oib,$date,$number,$premises,$device,$total,OPENSSL_ALGO_SHA1);
    }

    private static function calculate(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total, int $algorithm): string
    {
        if (!is_string($oib)) {
            throw new InvalidArgumentException('OIB mora biti tekst.');
        }
        EuropeanVatIdentity::assertOib($oib);
        if (!is_string($date) || preg_match('/\A[0-9]{2}\.[0-9]{2}\.[0-9]{4}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$date)!==1) {
            throw new InvalidArgumentException('Neispravan datum i vrijeme za ZKI.');
        }
        $date=str_replace('T',' ',$date);
        // Calendar validation without changing the wall-clock time printed on the invoice.
        $parsed=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$date,new DateTimeZone('UTC'));
        if ($parsed===false || $parsed->format('d.m.Y H:i:s')!==$date || substr($date,6,4)==='0000') {
            throw new InvalidArgumentException('Neispravan datum i vrijeme za ZKI.');
        }
        $parts=[];
        foreach ([$number,$premises,$device] as $part) {
            if (is_int($part)) {
                $part=(string)$part;
            }
            if (!is_string($part) || $part==='' || trim($part)!==$part || preg_match('/\A[^\p{C}\s]+\z/uD',$part)!==1) {
                throw new InvalidArgumentException('Neispravna oznaka računa, prostora ili uređaja za ZKI.');
            }
            $parts[]=$part;
        }
        if (is_int($total)) {
            $total=(string)$total;
        }
        if (!is_string($total) || preg_match('/\A(-?[0-9]+)(?:\.([0-9]{1,2}))?\z/D',$total,$amount)!==1) {
            throw new InvalidArgumentException('Iznos za ZKI mora biti egzaktan decimalni tekst ili cijeli broj.');
        }
        $total=$amount[1].'.'.str_pad($amount[2]??'',2,'0');
        $private=openssl_pkey_get_private($key);
        if ($private===false || (openssl_pkey_get_details($private)['type']??null)!==OPENSSL_KEYTYPE_RSA) {
            throw new InvalidArgumentException('Za ZKI je potreban privatni RSA ključ.');
        }
        if (!openssl_sign($oib.$date.implode('',$parts).$total,$signature,$private,$algorithm)) {
            throw new RuntimeException('Izračun zaštitnog koda nije uspio.');
        }
        // MD5 is the prescribed identifier encoding, not the signature algorithm.
        return md5($signature);
    }
}
