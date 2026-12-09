<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use OpenSSLAsymmetricKey;
use RuntimeException;

/** Reference authority for a separately administered host. Never expose as a public HTTP handler. */
final class PkiAnchorAuthority
{
    private string $directory;
    private OpenSSLAsymmetricKey $key;

    public function __construct(string $directory,private string $stream,string $privateKey)
    {
        PkiAnchorProtocol::stream($stream);
        $path=realpath($directory);
        if ($path===false || !is_dir($path) || is_link($directory) || !is_writable($path)
            || (DIRECTORY_SEPARATOR==='/' && (fileperms($path)&0077)!==0)) {
            throw new RuntimeException('Neispravna pohrana vanjskog PKI sidra.');
        }
        $key=openssl_pkey_get_private($privateKey);
        PkiAnchorProtocol::key($key);
        $this->directory=$path;
        $this->key=$key;
    }

    private function locked(callable $fn): mixed
    {
        $path=$this->directory.'/.lock';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Neispravno zaključavanje PKI sidra.');
        }
        $handle=@fopen($path,'c+b');
        if ($handle===false) {
            throw new RuntimeException('Nedostupno zaključavanje PKI sidra.');
        }
        try {
            if (!chmod($path,0600) || !flock($handle,LOCK_EX|LOCK_NB)) {
                throw new RuntimeException('PKI sidro je zaključano.');
            }
            return $fn();
        } finally {
            flock($handle,LOCK_UN);
            fclose($handle);
        }
    }

    private function state(): ?array
    {
        $path=$this->directory.'/floor.json';
        clearstatcache(true,$path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Neispravna pohrana PKI sidra.');
        }
        if (!is_file($path)) { return null; }
        $raw=@file_get_contents($path,false,null,0,8193);
        if ($raw===false) { throw new RuntimeException('PKI sidro nije čitljivo.'); }
        $value=PkiAnchorProtocol::decode($raw);
        if (count($value)!==2 || ($value['stream']??null)!==$this->stream) {
            throw new RuntimeException('PKI sidro pripada drugom izvoru.');
        }
        return PkiAnchorProtocol::metadata($value['metadata']??null);
    }

    private function sync(): void
    {
        $handle=@fopen($this->directory,'r');
        if ($handle===false) { throw new RuntimeException('PKI sidro ne podržava fsync direktorija.'); }
        try {
            if (!@fsync($handle)) { throw new RuntimeException('PKI sidro nije trajno potvrđeno.'); }
        } finally { fclose($handle); }
    }

    private function publish(array $metadata): void
    {
        $data=PkiAnchorProtocol::json(['stream'=>$this->stream,'metadata'=>$metadata]);
        $temp=$this->directory.'/.pending-'.bin2hex(random_bytes(16));
        $handle=@fopen($temp,'xb');
        if ($handle===false) { throw new RuntimeException('PKI zapis nije dostupan.'); }
        try {
            if (!chmod($temp,0600) || fwrite($handle,$data)!==strlen($data) || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('PKI zapis nije trajno pohranjen.');
            }
            fclose($handle);
            $handle=null;
            if (!rename($temp,$this->directory.'/floor.json')) { throw new RuntimeException('PKI objava nije uspjela.'); }
            $this->sync();
        } finally {
            if (is_resource($handle)) { fclose($handle); }
            if (is_file($temp)) { unlink($temp); }
        }
    }

    /** Explicit offline provisioning by the independent authority administrator only. */
    public function initialize(array $metadata): void
    {
        $this->locked(function () use ($metadata): void {
            if ($this->state()!==null) { throw new RuntimeException('PKI sidro već je inicijalizirano.'); }
            $metadata=PkiAnchorProtocol::metadata($metadata);
            if ($metadata['until']<=time() || $metadata['from']>time()+60) {
                throw new RuntimeException('Početna PKI granica nije aktualna.');
            }
            $this->publish($metadata);
        });
    }

    /** Authorized callers only. No remote enrollment, reset, deletion, or arbitrary path. */
    public function respond(string $encoded): string
    {
        if (strlen($encoded)>11000 || ($request=base64_decode($encoded,true))===false) {
            throw new RuntimeException('Neispravan PKI zahtjev.');
        }
        $data=PkiAnchorProtocol::decode($request);
        if (count($data)!==5 || ($data['version']??null)!==1 || ($data['stream']??null)!==$this->stream
            || !is_string($data['nonce']??null) || !preg_match('/^[a-f0-9]{64}$/D',$data['nonce'])
            || !in_array($data['action']??null,['read','advance'],true) || !array_key_exists('metadata',$data)
            || ($data['action']==='read' && $data['metadata']!==null)) {
            throw new RuntimeException('Neispravan PKI zahtjev.');
        }
        return $this->locked(function () use ($data,$request): string {
            $current=$this->state();
            if ($current===null) { throw new RuntimeException('PKI sidro nije inicijalizirano.'); }
            if ($data['action']==='advance') {
                $next=PkiAnchorProtocol::metadata($data['metadata']);
                PkiAnchorProtocol::assertAdvance($current,$next);
                if ($next['until']<=time() || $next['from']>time()+60) {
                    throw new RuntimeException('Nova PKI granica nije aktualna.');
                }
                if ($next!==$current) { $this->publish($next); }
                $current=$next;
            }
            $this->sync();
            $body=PkiAnchorProtocol::json(['version'=>1,'requestSha256'=>hash('sha256',$request),'metadata'=>$current]);
            if (!openssl_sign($body,$signature,$this->key,OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Potpis PKI sidra nije uspio.');
            }
            return PkiAnchorProtocol::json(['body'=>base64_encode($body),'signature'=>base64_encode($signature)]);
        });
    }
}
