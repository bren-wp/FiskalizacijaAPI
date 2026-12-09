<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;
use DateTimeImmutable;
use DateTimeZone;

/** One explicitly configured CRL distribution point and issuer per private directory. */
final class CrlRefreshStore
{
    private string $directory;
    private string $binary;

    public function __construct(string $directory,string $openssl,private string $issuer)
    {
        $path=realpath($directory);
        $binary=realpath($openssl);
        $cert=openssl_x509_parse($issuer);
        if ($path===false || !is_dir($path) || is_link($directory) || !is_writable($path)
            || (DIRECTORY_SEPARATOR==='/' && (fileperms($path)&0077)!==0)
            || $binary===false || !is_file($binary) || !is_executable($binary)
            || strlen($issuer)>65536 || substr_count($issuer,'-----BEGIN CERTIFICATE-----')!==1
            || $cert===false || !str_contains($cert['extensions']['basicConstraints']??'','CA:TRUE')
            || !str_contains($cert['extensions']['keyUsage']??'','CRL Sign')
            || $cert['validFrom_time_t']>time() || $cert['validTo_time_t']<=time()) {
            throw new RuntimeException('Neispravna CRL konfiguracija.');
        }
        $this->directory=$path;
        $this->binary=$binary;
    }

    private static function date(string $value): int
    {
        $value=preg_replace('/ +/',' ',trim($value));
        $date=DateTimeImmutable::createFromFormat('!M j H:i:s Y T',$value,new DateTimeZone('UTC'));
        $errors=DateTimeImmutable::getLastErrors();
        if ($date===false || !str_ends_with($value,' GMT') || ($errors!==false && ($errors['warning_count'] || $errors['error_count']))) {
            throw new RuntimeException('Neispravan CRL datum.');
        }
        return $date->getTimestamp();
    }

    /** Verify signature against the pinned issuer, then read signed ordering fields. */
    private function inspect(string $der): array
    {
        if ($der==='' || strlen($der)>16*1024*1024) {
            throw new RuntimeException('Neispravna CRL veličina.');
        }
        $dir=sys_get_temp_dir().'/brendigo-crl-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {
            throw new RuntimeException('CRL privremeni direktorij nije dostupan.');
        }
        try {
            foreach (['issuer.pem'=>$this->issuer,'list.der'=>$der] as $name=>$data) {
                if (file_put_contents($dir.'/'.$name,$data)!==strlen($data)) {
                    throw new RuntimeException('CRL privremeni zapis nije uspio.');
                }
            }
            [$exit,$out,$err]=PkiProcess::run([$this->binary,'crl','-inform','DER','-in',$dir.'/list.der',
                '-verify','-CAfile',$dir.'/issuer.pem','-no-CApath','-no-CAstore','-noout','-crlnumber','-lastupdate','-nextupdate']);
            if ($exit!==0 || trim($err)!=='verify OK'
                || !preg_match('/\AcrlNumber=0x([0-9A-Fa-f]{1,40})\r?\nlastUpdate=([^\r\n]+)\r?\nnextUpdate=([^\r\n]+)\s*\z/D',trim($out),$m)) {
                throw new RuntimeException('Potpis ili redni broj CRL liste nije potvrđen.');
            }
            // Reject trailing bytes and noncanonical encodings; preserve exact signed DER.
            [$exit,$out,$err]=PkiProcess::run([$this->binary,'crl','-inform','DER','-in',$dir.'/list.der','-outform','DER','-out',$dir.'/canonical.der']);
            $canonical=@file_get_contents($dir.'/canonical.der',false,null,0,16*1024*1024+1);
            if ($exit!==0 || trim($err)!=='' || $canonical!==$der) {
                throw new RuntimeException('CRL DER zapis nije kanonski.');
            }
            $number=ltrim(strtolower($m[1]),'0');
            $from=self::date($m[2]);
            $until=self::date($m[3]);
            if ($until<=$from) {
                throw new RuntimeException('Neispravan interval CRL liste.');
            }
            return ['number'=>$number===''?'0':$number,'from'=>$from,'until'=>$until,'sha256'=>hash('sha256',$der)];
        } finally {
            foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
            rmdir($dir);
        }
    }

    private static function compare(string $a,string $b): int
    {
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }

    private static function fresh(array $meta): void
    {
        if ($meta['from']>time()+60 || $meta['until']<=time()) {
            throw new RuntimeException('CRL lista nije aktualna.');
        }
    }

    private function current(): ?string
    {
        $path=$this->directory.'/current.der';
        clearstatcache(true,$path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Neispravan CRL zapis.');
        }
        if (!is_file($path)) {
            return null;
        }
        $der=@file_get_contents($path,false,null,0,16*1024*1024+1);
        if ($der===false) {
            throw new RuntimeException('CRL zapis nije čitljiv.');
        }
        return $der;
    }

    private function locked(callable $fn): mixed
    {
        $path=$this->directory.'/.lock';
        if (is_link($path)) {
            throw new RuntimeException('Neispravan CRL lock.');
        }
        $lock=@fopen($path,'c+b');
        if ($lock===false) {
            throw new RuntimeException('CRL zaključavanje nije dostupno.');
        }
        try {
            if (!chmod($path,0600) || !flock($lock,LOCK_EX|LOCK_NB)) {
                throw new RuntimeException('CRL spremište je zaključano ili nezaštićeno.');
            }
            return $fn();
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    private function syncDirectory(): void
    {
        $handle=@fopen($this->directory,'r');
        if ($handle===false) {
            throw new RuntimeException('CRL direktorij ne podržava sinkronizaciju.');
        }
        try {
            if (!@fsync($handle)) {
                throw new RuntimeException('CRL sinkronizacija direktorija nije uspjela.');
            }
        } finally {
            fclose($handle);
        }
    }

    /** Authenticate a new DER snapshot and atomically replace only a strictly newer list. */
    public function accept(string $der): array
    {
        return $this->locked(function () use ($der): array {
            $new=$this->inspect($der);
            self::fresh($new);
            $previous=$this->current();
            if ($previous!==null) {
                // Even an expired previous list remains the anti-rollback floor.
                $old=$this->inspect($previous);
                $cmp=self::compare($new['number'],$old['number']);
                if ($cmp<0 || $new['from']<$old['from'] || ($cmp===0 && $new['sha256']!==$old['sha256'])) {
                    throw new RuntimeException('CRL rollback ili konflikt rednog broja.');
                }
                if ($cmp===0) {
                    $this->syncDirectory();
                    return $new;
                }
            }
            $temp=$this->directory.'/.pending-'.bin2hex(random_bytes(16));
            $stream=@fopen($temp,'xb');
            if ($stream===false) {
                throw new RuntimeException('CRL transakcijski zapis nije dostupan.');
            }
            try {
                if (!chmod($temp,0600)) {
                    throw new RuntimeException('CRL zapis nije zaštićen.');
                }
                $offset=0;
                while ($offset<strlen($der)) {
                    $count=fwrite($stream,substr($der,$offset,65536));
                    if ($count===false || $count===0) {
                        throw new RuntimeException('CRL zapis nije dovršen.');
                    }
                    $offset+=$count;
                }
                if (!fflush($stream) || !fsync($stream)) {
                    throw new RuntimeException('CRL trajni zapis nije potvrđen.');
                }
                fclose($stream);
                $stream=null;
                if (!rename($temp,$this->directory.'/current.der')) {
                    throw new RuntimeException('CRL atomarna zamjena nije uspjela.');
                }
                $this->syncDirectory();
                return $new;
            } finally {
                if (is_resource($stream)) { fclose($stream); }
                if (is_file($temp)) { unlink($temp); }
            }
        });
    }

    /** Fetch only from an explicitly approved HTTPS source. No soft fail. */
    public function refresh(ApprovedPkiEndpoint $endpoint): array
    {
        return $this->accept($endpoint->request(null,'application/pkix-crl',16*1024*1024));
    }

    /** Signed metadata for scheduling, even if the existing list has expired. */
    public function currentMetadata(): ?array
    {
        return $this->locked(function (): ?array {
            $der=$this->current();
            return $der===null?null:$this->inspect($der);
        });
    }

    /** Always reauthenticate the stored list and its freshness before constructing a policy. */
    public function currentPem(): string
    {
        return $this->locked(function (): string {
            $der=$this->current();
            if ($der===null) {
                throw new RuntimeException('CRL lista još nije pribavljena.');
            }
            self::fresh($this->inspect($der));
            return "-----BEGIN X509 CRL-----\n".chunk_split(base64_encode($der),64,"\n")."-----END X509 CRL-----\n";
        });
    }
}
