<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Offline PKI verification using operator-provisioned signed CRLs and explicit roots. */
final class CertificateRevocationPolicy
{
    private string $binary;

    public function __construct(string $openssl,private string $roots,private string $crls,private string $intermediates='')
    {
        $path=realpath($openssl);
        if ($path===false || !is_file($path) || !is_executable($path)) {
            throw new RuntimeException('Nedostaje lokalni OpenSSL 3 runtime.');
        }
        $this->binary=$path;
        self::bundle($roots,'CERTIFICATE',false);
        self::bundle($crls,'X509 CRL',false);
        self::bundle($intermediates,'CERTIFICATE',true);
    }

    private static function bundle(string $pem,string $type,bool $optional): void
    {
        if ($optional && $pem==='') {
            return;
        }
        if ($pem==='' || strlen($pem)>16*1024*1024
            || !preg_match('~\A(?:\s*-----BEGIN '.$type.'-----[A-Za-z0-9+/=\r\n]+-----END '.$type.'-----\s*)+\z~D',$pem)) {
            throw new RuntimeException('Neispravan lokalni PEM paket za PKI provjeru.');
        }
    }

    /** Throws unless the supplied leaf has a valid chain and a current CRL for each issuer. */
    public function assertValid(string $certificate): void
    {
        self::bundle($certificate,'CERTIFICATE',false);
        if (substr_count($certificate,'-----BEGIN CERTIFICATE-----')!==1 || openssl_x509_read($certificate)===false) {
            throw new RuntimeException('Očekuje se jedan X.509 certifikat.');
        }
        $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'brendigo-pki-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('Nije moguće pripremiti PKI provjeru.');
        }
        try {
            $files=['leaf.pem'=>$certificate,'roots.pem'=>$this->roots,'crls.pem'=>$this->crls];
            if ($this->intermediates!=='') {
                $files['intermediates.pem']=$this->intermediates;
            }
            foreach ($files as $name=>$content) {
                if (file_put_contents($dir.'/'.$name,$content)!==strlen($content)) {
                    throw new RuntimeException('PKI privremeni zapis nije uspio.');
                }
            }
            $command=[$this->binary,'verify','-trusted',$dir.'/roots.pem','-CRLfile',$dir.'/crls.pem',
                '-crl_check_all','-auth_level','2','-x509_strict'];
            if (isset($files['intermediates.pem'])) {
                array_push($command,'-untrusted',$dir.'/intermediates.pem');
            }
            $command[]=$dir.'/leaf.pem';
            if (!function_exists('proc_open')) {
                throw new RuntimeException('Lokalna provjera opoziva nije dostupna.');
            }
            $proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,[]);
            if (!is_resource($proc)) {
                throw new RuntimeException('Pokretanje PKI provjere nije uspjelo.');
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1],false);
            stream_set_blocking($pipes[2],false);
            $deadline=hrtime(true)+10_000_000_000;
            $out='';
            $err='';
            $exit=-1;
            try {
                do {
                    $out.=fread($pipes[1],8192);
                    $err.=fread($pipes[2],8192);
                    if (strlen($out)+strlen($err)>65536 || hrtime(true)>$deadline) {
                        proc_terminate($proc,9);
                        throw new RuntimeException('PKI provjera prekoračila je ograničenja.');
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
                fclose($pipes[1]);
                fclose($pipes[2]);
                $close=proc_close($proc);
            }
            if (($exit===-1?$close:$exit)!==0 || trim($out)!==$dir.'/leaf.pem: OK') {
                throw new RuntimeException('Lanac certifikata ili aktualna CRL provjera nisu potvrđeni.');
            }
        } finally {
            foreach (glob($dir.'/*')?:[] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
