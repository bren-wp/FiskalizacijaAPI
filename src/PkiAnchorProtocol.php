<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Versioned, nonce-bound CRL floor protocol; one stream per issuer/distribution point. */
final class PkiAnchorProtocol
{
    public static function metadata(mixed $value): array
    {
        if (!is_array($value) || count($value)!==4 || !is_string($value['number']??null)
            || !preg_match('/^(?:0|[1-9a-f][0-9a-f]{0,39})$/D',$value['number'])
            || !is_int($value['from']??null) || !is_int($value['until']??null)
            || $value['from']<0 || $value['until']<=$value['from']
            || !is_string($value['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$value['sha256'])) {
            throw new RuntimeException('Neispravan PKI kontrolni zapis.');
        }
        return ['number'=>$value['number'],'from'=>$value['from'],'until'=>$value['until'],'sha256'=>$value['sha256']];
    }

    public static function assertAdvance(array $old,array $new): void
    {
        $old=self::metadata($old);
        $new=self::metadata($new);
        $cmp=strlen($new['number'])<=>strlen($old['number']) ?: strcmp($new['number'],$old['number']);
        if ($cmp<0 || $new['from']<$old['from'] || ($cmp===0 && $old!==$new)) {
            throw new RuntimeException('Vanjsko PKI sidro odbilo je rollback ili konflikt.');
        }
    }

    public static function stream(string $stream): void
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$stream)) {
            throw new RuntimeException('Neispravan identitet PKI izvora.');
        }
    }

    public static function json(array $data): string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    }

    public static function decode(string $bytes): array
    {
        if (strlen($bytes)>8192) {
            throw new RuntimeException('Neispravan PKI protokol.');
        }
        $value=json_decode($bytes,true,8);
        if (!is_array($value) || array_is_list($value)) {
            throw new RuntimeException('Neispravan PKI protokol.');
        }
        return $value;
    }

    public static function key(mixed $key): void
    {
        $details=$key===false?false:openssl_pkey_get_details($key);
        if ($details===false || $details['type']!==OPENSSL_KEYTYPE_RSA || $details['bits']<2048) {
            throw new RuntimeException('PKI sidro zahtijeva zaseban RSA ključ od najmanje 2048 bita.');
        }
    }
}
