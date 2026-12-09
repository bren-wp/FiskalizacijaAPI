<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Strict handshake-time CRL chain validation and mandatory leaf OCSP stapling. */
final class TlsRevocationPolicy
{
    /** @param CrlRefreshStore[] $stores */
    public function __construct(private string $roots,private array $stores)
    {
        if (strlen($roots)>16*1024*1024
            || !preg_match('~\A(?:\s*-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\r\n]+-----END CERTIFICATE-----\s*)+\z~D',$roots)
            || !array_is_list($stores) || count($stores)<1 || count($stores)>16) {
            throw new RuntimeException('Nepotpuna TLS PKI konfiguracija.');
        }
        foreach ($stores as $store) {
            if (!$store instanceof CrlRefreshStore) {
                throw new RuntimeException('Neispravno TLS CRL spremište.');
            }
        }
    }

    /** Keeps snapshot files alive for exactly the transfer lifetime. */
    public function prepare(): TlsRevocationContext
    {
        $crls='';
        foreach ($this->stores as $store) {
            $crls.=$store->currentPem();
            if (strlen($crls)>16*1024*1024) {
                throw new RuntimeException('TLS CRL paket prekoračuje ograničenje.');
            }
        }
        return new TlsRevocationContext($this->roots,$crls);
    }
}
