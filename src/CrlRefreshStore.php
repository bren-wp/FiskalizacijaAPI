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
    private ?string $checkpoint=null;

    public function __construct(string $directory,string $openssl,private string $issuer,?string $checkpointDirectory=null,private ?PkiExternalAnchor $externalAnchor=null)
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
        if ($externalAnchor!==null && $checkpointDirectory===null) {
            throw new RuntimeException('Vanjsko PKI sidro zahtijeva lokalnu kontrolnu pohranu.');
        }
        $this->directory=$path;
        $this->binary=$binary;
        if ($checkpointDirectory!==null) {
            $cp=realpath($checkpointDirectory);
            if ($cp===false || !is_dir($cp) || !is_writable($cp) || is_link($checkpointDirectory)
                || (DIRECTORY_SEPARATOR==='/' && (fileperms($cp)&0077)!==0)
                || $cp===$path || str_starts_with($cp,$path.DIRECTORY_SEPARATOR) || str_starts_with($path,$cp.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('CRL kontrolna pohrana mora biti zaseban privatni direktorij.');
            }
            $this->checkpoint=$cp;
        }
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

    private static function assertLocalAdvance(array $old,array $new,string $message): void
    {
        try {
            PkiAnchorProtocol::assertAdvance($old,$new);
        } catch (RuntimeException $e) {
            throw new RuntimeException($message,0,$e);
        }
    }

    private static function fresh(array $meta): void
    {
        if ($meta['from']>time()+60 || $meta['until']<=time()) {
            throw new RuntimeException('CRL lista nije aktualna.');
        }
    }

    private function current(?string $directory=null): ?string
    {
        $path=($directory??$this->directory).'/current.der';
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
        // The independent checkpoint lock serializes all users of the same floor.
        $path=($this->checkpoint??$this->directory).'/.lock';
        clearstatcache(true,$path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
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

    private function syncDirectory(?string $directory=null): void
    {
        $handle=@fopen($directory??$this->directory,'r');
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
            $previous=$this->checkedCurrent();
            if ($previous!==null) {
                // Even an expired previous list remains the anti-rollback floor.
                $old=$this->inspect($previous);
                self::assertLocalAdvance($old,$new,'CRL rollback ili konflikt rednog broja.');
                if ($new['number']===$old['number']) {
                    if ($this->checkpoint!==null) {
                        $this->syncDirectory($this->checkpoint);
                    }
                    $this->syncDirectory();
                    return $new;
                }
            }
            $this->externalAnchor?->advance($new);
            if ($this->checkpoint!==null) {
                // Commit the floor first; a crash before cache publication is recoverable.
                $this->publish($this->checkpoint,$der);
            }
            $this->publish($this->directory,$der);
            return $new;
        });
    }

    private function publish(string $directory,string $der): void
    {
        $temp=$directory.'/.pending-'.bin2hex(random_bytes(16));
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
            if (!rename($temp,$directory.'/current.der')) {
                throw new RuntimeException('CRL atomarna zamjena nije uspjela.');
            }
            $this->syncDirectory($directory);
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            if (is_file($temp)) { unlink($temp); }
        }
    }

    /** Explicit enrollment after independently checking the current issuer snapshot.
     * Never silently enroll a restored cache when the checkpoint is missing.
     */
    public function enrollCheckpoint(string $trustedDer): void
    {
        $this->locked(function () use ($trustedDer): void {
            if ($this->checkpoint===null || $this->current($this->checkpoint)!==null) {
                throw new RuntimeException('CRL kontrolna pohrana nije nova.');
            }
            $meta=$this->inspect($trustedDer);
            self::fresh($meta);
            $cache=$this->current();
            if ($cache!==null) {
                $old=$this->inspect($cache);
                self::assertLocalAdvance($old,$meta,'CRL rollback pri upisu kontrolne pohrane.');
            }
            $this->externalAnchor?->assertCurrent($meta);
            $this->publish($this->checkpoint,$trustedDer);
            $this->publish($this->directory,$trustedDer);
        });
    }

    private function floor(): ?string
    {
        if ($this->checkpoint===null) {
            return $this->current();
        }
        $der=$this->current($this->checkpoint);
        if ($der===null) {
            throw new RuntimeException('Nedostaje neovisna CRL kontrolna pohrana.');
        }
        return $der;
    }

    private function checkedCurrent(): ?string
    {
        $der=$this->current();
        if ($this->checkpoint!==null && $der!==$this->floor()) {
            throw new RuntimeException('CRL cache ne odgovara neovisnoj kontrolnoj pohrani.');
        }
        if ($this->externalAnchor!==null) {
            if ($der===null) { throw new RuntimeException('Nedostaje CRL za vanjsko PKI sidro.'); }
            $this->externalAnchor->assertCurrent($this->inspect($der));
        }
        return $der;
    }

    /** Recover the cache from the independent authenticated floor, never from an older backup. */
    public function recoverCheckpoint(): void
    {
        $this->locked(function (): void {
            if ($this->checkpoint===null) {
                throw new RuntimeException('Nedostaje neovisna CRL kontrolna pohrana.');
            }
            $der=$this->floor();
            $meta=$this->inspect($der);
            $this->externalAnchor?->assertCurrent($meta);
            $cache=$this->current();
            if ($cache!==null) {
                $old=$this->inspect($cache);
                self::assertLocalAdvance($old,$meta,'CRL kontrolna pohrana starija je od cachea.');
            }
            $this->publish($this->directory,$der);
        });
    }

    /** Restore both local copies from an independently acquired DER matching the external floor. */
    public function recoverExternal(string $der): void
    {
        $this->locked(function () use ($der): void {
            if ($this->externalAnchor===null || $this->checkpoint===null) {
                throw new RuntimeException('Vanjsko PKI sidro nije konfigurirano.');
            }
            $meta=$this->inspect($der);
            $this->externalAnchor->assertCurrent($meta);
            foreach ([$this->current(),$this->current($this->checkpoint)] as $local) {
                if ($local!==null) {
                    PkiAnchorProtocol::assertAdvance($this->inspect($local),$meta);
                }
            }
            $this->publish($this->checkpoint,$der);
            $this->publish($this->directory,$der);
        });
    }

    /** Explicit recovery policy for an interrupted refresh. Never advance the external floor here. */
    public function recoverInterruptedRefresh(ApprovedPkiEndpoint $endpoint): void
    {
        try {
            $this->recoverCheckpoint();
            return;
        } catch (RuntimeException $e) {
            if ($this->externalAnchor===null) {
                throw $e;
            }
        }
        // Only a signed DER matching the existing external floor may restore local state.
        // If the issuer already replaced that exact snapshot, operator recovery is required.
        $this->recoverExternal($endpoint->request(null,'application/pkix-crl',16*1024*1024));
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
            $der=$this->checkedCurrent();
            return $der===null?null:$this->inspect($der);
        });
    }

    /** Always reauthenticate the stored list and its freshness before constructing a policy. */
    public function currentPem(): string
    {
        return $this->locked(function (): string {
            $der=$this->checkedCurrent();
            if ($der===null) {
                throw new RuntimeException('CRL lista još nije pribavljena.');
            }
            self::fresh($this->inspect($der));
            return "-----BEGIN X509 CRL-----\n".chunk_split(base64_encode($der),64,"\n")."-----END X509 CRL-----\n";
        });
    }
}
