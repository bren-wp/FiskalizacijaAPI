<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Private, short-lived handshake configuration; no credential keys are stored. */
final class TlsRevocationContext
{
    private ?string $directory=null;

    public function __construct(string $roots,string $crls)
    {
        $version=curl_version();
        if (!defined('CURLOPT_CRLFILE') || !defined('CURLOPT_SSL_VERIFYSTATUS')
            || !str_starts_with($version['ssl_version']??'','OpenSSL/')) {
            throw new RuntimeException('Stroga TLS provjera zahtijeva libcurl s OpenSSL backendom.');
        }
        $dir=sys_get_temp_dir().'/brendigo-tls-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('TLS privremeni direktorij nije dostupan.');
        }
        $this->directory=$dir;
        try {
            if (!mkdir($dir.'/empty-ca',0700)) {
                throw new RuntimeException('TLS CA direktorij nije dostupan.');
            }
            foreach (['roots.pem'=>$roots,'crls.pem'=>$crls] as $name=>$data) {
                if (file_put_contents($dir.'/'.$name,$data)!==strlen($data) || !chmod($dir.'/'.$name,0600)) {
                    throw new RuntimeException('TLS PKI zapis nije uspio.');
                }
            }
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function apply(\CurlHandle $handle): void
    {
        if ($this->directory===null || !curl_setopt_array($handle,[
            CURLOPT_CAINFO=>$this->directory.'/roots.pem',
            CURLOPT_CAPATH=>$this->directory.'/empty-ca',
            CURLOPT_CRLFILE=>$this->directory.'/crls.pem',
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_SSL_VERIFYSTATUS=>true,
            CURLOPT_SSL_SESSIONID_CACHE=>false,
            CURLOPT_FRESH_CONNECT=>true,
            CURLOPT_FORBID_REUSE=>true,
        ])) {
            throw new RuntimeException('Stroga TLS provjera nije konfigurirana.');
        }
    }

    public function close(): void
    {
        if ($this->directory!==null) {
            foreach (['roots.pem','crls.pem'] as $name) {
                if (is_file($this->directory.'/'.$name)) { unlink($this->directory.'/'.$name); }
            }
            if (is_dir($this->directory.'/empty-ca')) { rmdir($this->directory.'/empty-ca'); }
            rmdir($this->directory);
            $this->directory=null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function __clone() {}
}
