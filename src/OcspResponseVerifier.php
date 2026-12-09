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
            if (!function_exists('proc_open')) {
                throw new RuntimeException('OCSP proces nije dostupan.');
            }
            $proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['LC_ALL'=>'C']);
            if (!is_resource($proc)) {
                throw new RuntimeException('OCSP proces nije pokrenut.');
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1],false);
            stream_set_blocking($pipes[2],false);
            $out=''; $err=''; $exit=-1;
            $deadline=hrtime(true)+10_000_000_000;
            try {
                do {
                    $out.=fread($pipes[1],8192);
                    $err.=fread($pipes[2],8192);
                    if (strlen($out)+strlen($err)>65536 || hrtime(true)>$deadline) {
                        proc_terminate($proc,9);
                        throw new RuntimeException('OCSP provjera prekoračila je ograničenja.');
                    }
                    $status=proc_get_status($proc);
                    if (!$status['running'] && $status['exitcode']>=0) {
                        $exit=$status['exitcode'];
                    }
                    if ($status['running'] || !feof($pipes[1]) || !feof($pipes[2])) {
                        usleep(10000);
                    }
                } while ($status['running'] || !feof($pipes[1]) || !feof($pipes[2]));
            } finally {
                fclose($pipes[1]); fclose($pipes[2]);
                $close=proc_close($proc);
            }
            // OpenSSL may warn about freshness without a nonzero exit; require exact positive output.
            $pattern='~\A'.preg_quote($dir.'/leaf.pem','~').': good\r?\n\s*This Update: ([^\r\n]+)\r?\n\s*Next Update: ([^\r\n]+)\s*\z~D';
            if (($exit===-1?$close:$exit)!==0 || trim($err)!=='Response verify OK' || !preg_match($pattern,trim($out),$m)) {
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
}
