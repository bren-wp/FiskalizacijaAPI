<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Date-versioned ZKI under NN 153/2025 art. 16 and NN 97/2026 art. 5, 13; distinct from XMLDSig. */
final class F1Zki
{
    public static function generate(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total): string
    {
        return self::calculate($key,$oib,$date,$number,$premises,$device,$total,null);
    }

    /** Explicit reconstruction of the original SHA1 profile; preserves legacy lexical bytes. */
    public static function reconstructHistoricalSha1(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total): string
    {
        return self::calculate($key,$oib,$date,$number,$premises,$device,$total,OPENSSL_ALGO_SHA1);
    }

    private static function calculate(mixed $key, mixed $oib, mixed $date, mixed $number, mixed $premises, mixed $device, mixed $total, ?int $algorithm): string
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
        if ($algorithm===null) {
            // The invoice issuance date, not the transmission or current system date, selects the profile.
            $algorithm=$parsed->format('Y-m-d')<'2027-01-01'?OPENSSL_ALGO_SHA1:OPENSSL_ALGO_SHA256;
            $total=F1Decimal::amount($total);
        } else {
            if (is_int($total)) {
                $total=(string)$total;
            }
            if (!is_string($total) || preg_match('/\A(-?[0-9]+)(?:\.([0-9]{1,2}))?\z/D',$total,$amount)!==1) {
                throw new InvalidArgumentException('Iznos za ZKI mora biti egzaktan decimalni tekst ili cijeli broj.');
            }
            $total=$amount[1].'.'.str_pad($amount[2]??'',2,'0');
        }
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
