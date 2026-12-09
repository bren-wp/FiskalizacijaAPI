<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Trajne, atomarne oznake pokušaja. Direktorij mora biti privatan i trajan. */
final class F2ReplayJournal
{
    private const MAGIC = "BRF2J\x01\x00\x00";
    private const MAX = 16*1024*1024;
    private string $directory;

    public function __construct(string $directory, private ?string $encryptionKey = null, private bool $legacyReadOnly = false)
    {
        $path = realpath($directory);
        if ($path === false || !is_dir($path) || !is_writable($path) || is_link($directory)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0077) !== 0)) {
            throw new RuntimeException('F2 dnevnik zahtijeva postojeći privatni direktorij (0700).');
        }
        if ($encryptionKey !== null && strlen($encryptionKey) !== 32) {
            throw new RuntimeException('F2 dnevnik zahtijeva 32-bajtni slučajni ključ.');
        }
        $this->directory = $path;
    }

    /** Atomski rezervira identifikator. Ne briše se nakon nepoznatog ishoda. */
    public function claim(string $environment,string $kind,string $identifier): void
    {
        if ($this->legacyReadOnly) {
            throw new RuntimeException('Dnevnik je otvoren samo za oporavak.');
        }
        $path = $this->path($environment,$kind,$identifier);
        // mkdir is an atomic exclusive reservation on a supported local filesystem.
        // Never remove a successful claim, even when later processing fails.
        if (!@mkdir($path,0700)) {
            throw new RuntimeException('Ponovljeni F2 identifikator ili nedostupan dnevnik; ishod zahtijeva provjeru.');
        }
        $this->syncDirectory($this->directory);
    }

    private function path(string $environment,string $kind,string $identifier): string
    {
        if (!in_array($environment,['EDUC','PROD'],true)
            || !in_array($kind,['request','response','server-id'],true)
            || $identifier === '' || strlen($identifier)>512) {
            throw new RuntimeException('Neispravan identifikator F2 dnevnika.');
        }
        return $this->directory.DIRECTORY_SEPARATOR.hash('sha256',$environment."\0".$kind."\0".$identifier);
    }

    private function syncDirectory(string $path): void
    {
        $stream = @fopen($path,'r');
        if ($stream === false) {
            throw new RuntimeException('Datotečni sustav ne podržava sigurnu sinkronizaciju dnevnika.');
        }
        try {
            if (!@fsync($stream)) {
                throw new RuntimeException('Sinkronizacija F2 dnevnika nije uspjela.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function requireEncryption(): void
    {
        if ($this->legacyReadOnly || $this->encryptionKey === null) {
            throw new RuntimeException('Za zapis F2 transakcije obvezan je 32-bajtni ključ šifriranja.');
        }
    }

    private function aad(string $path): string
    {
        if ($path === $this->directory.'/.key-check') {
            return self::MAGIC."\0journal-key";
        }
        return self::MAGIC.basename(dirname($path))."\0".basename($path);
    }

    private function encrypt(string $path,string $bytes): string
    {
        $this->requireEncryption();
        $nonce=random_bytes(12);
        $cipher=openssl_encrypt($bytes,'aes-256-gcm',$this->encryptionKey,OPENSSL_RAW_DATA,$nonce,$tag,$this->aad($path),16);
        if ($cipher===false || strlen($tag)!==16) {
            throw new RuntimeException('Šifriranje F2 zapisa nije uspjelo.');
        }
        return self::MAGIC.$nonce.$tag.$cipher;
    }

    /** Publishes an immutable authenticated ciphertext; never overwrites a record. */
    private function publish(string $directory,string $name,string $bytes): void
    {
        if (!is_dir($directory) || is_link($directory) || $bytes === '' || strlen($bytes)>16*1024*1024) {
            throw new RuntimeException('Neispravan zapis F2 dnevnika.');
        }
        $data = $this->encrypt($directory.'/'.$name,$bytes);
        $temp = $directory.'/.pending-'.bin2hex(random_bytes(16));
        $stream = @fopen($temp,'xb');
        if ($stream === false) {
            throw new RuntimeException('Nije moguće otvoriti transakcijski zapis.');
        }
        try {
            if (!@chmod($temp,0600)) {
                throw new RuntimeException('Nije moguće zaštititi zapis.');
            }
            $offset = 0;
            while ($offset < strlen($data)) {
                $count = fwrite($stream,substr($data,$offset,65536));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Zapis F2 dnevnika nije dovršen.');
                }
                $offset += $count;
            }
            if (!fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('Trajni zapis F2 dnevnika nije potvrđen.');
            }
            fclose($stream);
            $stream = null;
            // Atomic create-if-absent, on the same supported local filesystem.
            if (!@link($temp,$directory.'/'.$name)) {
                throw new RuntimeException('Zapis već postoji ili ga nije moguće atomarno objaviti.');
            }
            $this->syncDirectory($directory);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($temp);
        }
    }

    private function read(string $path): ?string
    {
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Neispravna datoteka F2 dnevnika.');
        }
        $data = @file_get_contents($path,false,null,0,self::MAX+66);
        if ($data===false || strlen($data)>self::MAX+65) {
            throw new RuntimeException('Neispravan zapis F2 dnevnika.');
        }
        if (str_starts_with($data,self::MAGIC)) {
            if ($this->encryptionKey===null || strlen($data)<37 || strlen($data)>self::MAX+36) {
                throw new RuntimeException('Nedostaje ključ ili je oštećen šifrirani F2 zapis.');
            }
            $plain=openssl_decrypt(substr($data,36),'aes-256-gcm',$this->encryptionKey,OPENSSL_RAW_DATA,
                substr($data,8,12),substr($data,20,16),$this->aad($path));
            if ($plain===false || $plain==='') {
                throw new RuntimeException('Autentifikacija šifriranog F2 zapisa nije uspjela.');
            }
            return $plain;
        }
        // Never silently downgrade authenticated records to legacy checksums.
        if (!$this->legacyReadOnly || strlen($data)<66 || $data[64]!=="\n"
            || !hash_equals(substr($data,0,64),hash('sha256',substr($data,65)))) {
            throw new RuntimeException('Nepodržan ili neautentificiran F2 zapis.');
        }
        return substr($data,65);
    }

    /** One key per journal; concurrent initializers must authenticate the same marker. */
    private function ensureKey(): void
    {
        $this->requireEncryption();
        $path=$this->directory.'/.key-check';
        $expected='Brendigo F2 journal key v1';
        if ($this->read($path)===null) {
            try {
                $this->publish($this->directory,'.key-check',$expected);
            } catch (RuntimeException $e) {
                // A concurrent process may have published the marker first.
                if (!is_file($path) || is_link($path)) {
                    throw $e;
                }
            }
        }
        if ($this->read($path)!==$expected) {
            throw new RuntimeException('Ključ nije potvrđen za F2 dnevnik.');
        }
        $this->syncDirectory($this->directory);
    }

    /** Reserve and persist the exact request BEFORE any network I/O. */
    public function begin(string $environment,string $id,string $soap): void
    {
        $this->requireEncryption();
        if (F2SoapClient::requestContext($soap)['localId']!==$id) {
            throw new RuntimeException('Identifikator zahtjeva nije usklađen s dnevnikom.');
        }
        $this->path($environment,'request',$id);
        $this->ensureKey();
        $this->claim($environment,'request',$id);
        $this->publish($this->path($environment,'request',$id),'request.xml',$soap);
    }

    /** Store a received candidate before authenticating it; never implies acceptance. */
    public function recordResponse(string $environment,string $id,string $soap): void
    {
        $this->requireEncryption();
        $dir=$this->path($environment,'request',$id);
        if (is_link($dir) || $this->read($dir.'/request.xml')===null) {
            throw new RuntimeException('Nedostaje trajni izvorni zahtjev.');
        }
        $this->ensureKey();
        $this->publish($dir,'response.xml',$soap);
    }

    /** Only the authenticated transport calls this after successful replay checks. */
    public function complete(string $environment,string $id,array $result): void
    {
        $this->requireEncryption();
        $dir=$this->path($environment,'request',$id);
        if (is_link($dir)) {
            throw new RuntimeException('Neispravan direktorij F2 transakcije.');
        }
        $candidate=$this->read($dir.'/response.xml');
        if ($candidate===null || ($result['localId']??null)!==$id
            || ($result['responseXml']??null)!==$candidate) {
            throw new RuntimeException('Rezultat ne odgovara trajno pohranjenom odgovoru.');
        }
        $this->ensureKey();
        unset($result['responseXml']);
        $result['responseSha256']=hash('sha256',$candidate);
        $this->publish($dir,'result.json',json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    /** Local recovery only. No method resends or declares an uncertain outcome accepted. */
    public function recover(string $environment,string $id): array
    {
        $dir=$this->path($environment,'request',$id);
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
            throw new RuntimeException('Neispravan direktorij F2 transakcije.');
        }
        if (!is_dir($dir)) {
            return ['state'=>'not-found'];
        }
        $request=$this->read($dir.'/request.xml');
        $response=$this->read($dir.'/response.xml');
        $raw=$this->read($dir.'/result.json');
        if ($raw===null) {
            return ['state'=>'unknown','requestXml'=>$request,'candidateResponseXml'=>$response];
        }
        $result=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if ($request===null || $response===null || ($result['localId']??null)!==$id
            || ($result['responseSha256']??null)!==hash('sha256',$response)
            || F2SoapClient::requestContext($request)['localId']!==$id) {
            throw new RuntimeException('Nedosljedan transakcijski zapis F2 dnevnika.');
        }
        return ['state'=>'recorded','requestXml'=>$request,'responseXml'=>$response,'result'=>$result];
    }
}
