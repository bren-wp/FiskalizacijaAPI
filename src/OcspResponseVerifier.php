<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;
use DateTimeImmutable;
use DateTimeZone;

/** Verifies a provisioned OCSP DER response; no implicit network or soft fail. */
final class OcspResponseVerifier
{
    private string $binary;

    public function __construct(string $openssl,private CertificateRevocationPolicy $chainPolicy,private string $roots)
    {
        $path=realpath($openssl);
        if ($path===false || !is_file($path) || !is_executable($path) || $roots==='' || strlen($roots)>16*1024*1024
            || !preg_match('~\A(?:\s*-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\r\n]+-----END CERTIFICATE-----\s*)+\z~D',$roots)) {
            throw new RuntimeException('Neispravna OCSP konfiguracija.');
        }
        $this->binary=$path;
    }

    private static function timestamp(string $value): int
    {
        $value=preg_replace('/ +/',' ',trim($value));
        $date=DateTimeImmutable::createFromFormat('!M j H:i:s Y T',$value,new DateTimeZone('UTC'));
        $errors=DateTimeImmutable::getLastErrors();
        if ($date===false || !str_ends_with($value,' GMT') || ($errors!==false && ($errors['warning_count'] || $errors['error_count']))) {
            throw new RuntimeException('Neispravan OCSP datum.');
        }
        return $date->getTimestamp();
    }

    /** Require a matching authorized signature, good status and bounded freshness. */
    public function assertGood(string $leaf,string $issuer,string $der): void
    {
        if ($der==='' || strlen($der)>1024*1024 || strlen($issuer)>65536
            || substr_count($issuer,'-----BEGIN CERTIFICATE-----')!==1 || openssl_x509_read($issuer)===false
            || openssl_x509_verify($leaf,$issuer)!==1) {
            throw new RuntimeException('Neispravan OCSP certifikat, izdavatelj ili odgovor.');
        }
        $this->chainPolicy->assertValid($leaf);
        $dir=sys_get_temp_dir().'/brendigo-ocsp-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('OCSP privremeni direktorij nije dostupan.');
        }
        try {
            foreach (['leaf.pem'=>$leaf,'issuer.pem'=>$issuer,'roots.pem'=>$this->roots,'response.der'=>$der] as $name=>$data) {
                if (file_put_contents($dir.'/'.$name,$data)!==strlen($data)) {
                    throw new RuntimeException('OCSP zapis nije uspio.');
                }
            }
            $command=[$this->binary,'ocsp','-issuer',$dir.'/issuer.pem','-cert',$dir.'/leaf.pem',
                '-respin',$dir.'/response.der','-CAfile',$dir.'/roots.pem','-no-CApath','-no-CAstore',
                '-verify_other',$dir.'/issuer.pem','-no_nonce','-validity_period','60','-status_age','3600','-auth_level','2'];
            [$exit,$out,$err]=PkiProcess::run($command);
            // OpenSSL may warn about freshness without a nonzero exit; require exact positive output.
            $pattern='~\A'.preg_quote($dir.'/leaf.pem','~').': good\r?\n\s*This Update: ([^\r\n]+)\r?\n\s*Next Update: ([^\r\n]+)\s*\z~D';
            if ($exit!==0 || trim($err)!=='Response verify OK' || !preg_match($pattern,trim($out),$m)) {
                throw new RuntimeException('OCSP odgovor nije potvrdio valjan certifikat.');
            }
            $now=time();
            $from=self::timestamp($m[1]); $until=self::timestamp($m[2]);
            if ($from>$now+60 || $from<$now-3600 || $until<=$now || $until<=$from) {
                throw new RuntimeException('OCSP odgovor nije aktualan.');
            }
        } finally {
            foreach (glob($dir.'/*')?:[] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
    /** Generate a fresh nonce and retain exactly the sent request for verification. */
    public function createRequest(string $leaf,string $issuer): string
    {
        $this->chainPolicy->assertValid($leaf);
        if (openssl_x509_verify($leaf,$issuer)!==1 || strlen($issuer)>65536) {
            throw new RuntimeException('OCSP izdavatelj ne odgovara certifikatu.');
        }
        $dir=sys_get_temp_dir().'/brendigo-ocsp-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('OCSP direktorij nije dostupan.');
        }
        try {
            foreach (['leaf.pem'=>$leaf,'issuer.pem'=>$issuer] as $name=>$data) {
                if (file_put_contents($dir.'/'.$name,$data)!==strlen($data)) {
                    throw new RuntimeException('OCSP zapis nije uspio.');
                }
            }
            [$exit,$out,$err]=PkiProcess::run([$this->binary,'ocsp','-issuer',$dir.'/issuer.pem','-cert',$dir.'/leaf.pem','-nonce','-reqout',$dir.'/request.der']);
            $request=@file_get_contents($dir.'/request.der',false,null,0,65537);
            if ($exit!==0 || trim($err)!=='' || $request===false || $request==='' || strlen($request)>65536) {
                throw new RuntimeException('Generiranje OCSP zahtjeva nije uspjelo.');
            }
            return $request;
        } finally {
            foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
            rmdir($dir);
        }
    }

    public function assertMatchingNonce(string $request,string $der,string $issuer): void
    {
        if ($request==='' || strlen($request)>65536 || $der==='' || strlen($der)>1024*1024 || strlen($issuer)>65536
            || openssl_x509_read($issuer)===false) {
            throw new RuntimeException('Neispravan OCSP zahtjev ili odgovor.');
        }
        $dir=sys_get_temp_dir().'/brendigo-ocsp-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('OCSP direktorij nije dostupan.');
        }
        try {
            foreach (['request.der'=>$request,'response.der'=>$der,'issuer.pem'=>$issuer,'roots.pem'=>$this->roots] as $name=>$data) {
                if (file_put_contents($dir.'/'.$name,$data)!==strlen($data)) {
                    throw new RuntimeException('OCSP zapis nije uspio.');
                }
            }
            [$exit,$out,$err]=PkiProcess::run([$this->binary,'ocsp','-reqin',$dir.'/request.der','-req_text']);
            if ($exit!==0 || trim($err)!=='' || preg_match_all('/^\s*OCSP Nonce:\s*$/m',$out)!==1) {
                throw new RuntimeException('OCSP zahtjev nema jednoznačan nonce.');
            }
            // Do not add -cert here: it can generate another request and another nonce.
            [$exit,$out,$err]=PkiProcess::run([$this->binary,'ocsp','-reqin',$dir.'/request.der','-respin',$dir.'/response.der',
                '-CAfile',$dir.'/roots.pem','-no-CApath','-no-CAstore','-verify_other',$dir.'/issuer.pem','-auth_level','2']);
            if ($exit!==0 || trim($out)!=='' || trim($err)!=='Response verify OK') {
                throw new RuntimeException('OCSP nonce ili potpis nisu potvrđeni.');
            }
        } finally {
            foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
            rmdir($dir);
        }
    }

    /** Fetches the response for an internally generated nonce and checks status separately. */
    public function checkOnline(string $leaf,string $issuer,ApprovedPkiEndpoint $endpoint): void
    {
        $request=$this->createRequest($leaf,$issuer);
        $response=$endpoint->request($request,'application/ocsp-response',1024*1024);
        $this->assertMatchingNonce($request,$response,$issuer);
        $this->assertGood($leaf,$issuer,$response);
    }
}
