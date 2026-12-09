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
    private bool $maintenance = false;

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
        $this->assertWritable();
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
        $this->assertWritable();
        if ($this->legacyReadOnly || $this->encryptionKey === null) {
            throw new RuntimeException('Za zapis F2 transakcije obvezan je 32-bajtni ključ šifriranja.');
        }
    }

    private function aad(string $path): string
    {
        if (dirname($path) === $this->directory && str_starts_with(basename($path),'.')) {
            return self::MAGIC."\0".(basename($path)==='.key-check'?'journal-key':basename($path));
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
        $this->publishBytes($directory,$name,$this->encrypt($directory.'/'.$name,$bytes));
    }

    private function publishBytes(string $directory,string $name,string $data): void
    {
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
        $this->assertReady();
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
    private function markerExists(string $name): bool
    {
        $path=$this->directory.'/'.$name;
        clearstatcache(true,$path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Neispravan marker F2 migracije.');
        }
        return is_file($path);
    }

    private function assertReady(): void
    {
        if ($this->maintenance) {
            return;
        }
        $incoming=$this->markerExists('.migration-in');
        $complete=$this->markerExists('.migration-complete');
        if ($incoming || $complete) {
            if (!$incoming || !$complete ||
                $this->read($this->directory.'/.migration-in')!==$this->read($this->directory.'/.migration-complete') ||
                !$this->markerExists('.key-check') ||
                $this->read($this->directory.'/.key-check')!=='Brendigo F2 journal key v1') {
                throw new RuntimeException('F2 migracija nije dovršena ili autentificirana.');
            }
        }
    }

    private function assertWritable(): void
    {
        if (!$this->maintenance) {
            $this->assertReady();
            if ($this->markerExists('.migration-out')) {
                throw new RuntimeException('Izvorni F2 dnevnik je zamrznut za migraciju.');
            }
        }
    }

    /** Inventory includes empty reservations, never promotes orphaned pending files. */
    private function inventory(): array
    {
        $result=[];
        foreach (new \FilesystemIterator($this->directory,\FilesystemIterator::SKIP_DOTS) as $entry) {
            $name=$entry->getFilename();
            if ($entry->isLink()) {
                throw new RuntimeException('Simbolička poveznica u F2 dnevniku.');
            }
            if (in_array($name,['.key-check','.migration-in','.migration-out','.migration-complete'],true)
                || preg_match('/^\.pending-[a-f0-9]{32}$/D',$name)) {
                if (!$entry->isFile()) {
                    throw new RuntimeException('Neispravan metapodatak F2 dnevnika.');
                }
                continue;
            }
            if (!$entry->isDir() || !preg_match('/^[a-f0-9]{64}$/D',$name)) {
                throw new RuntimeException('Nepoznata stavka F2 dnevnika.');
            }
            $records=[];
            foreach (new \FilesystemIterator($entry->getPathname(),\FilesystemIterator::SKIP_DOTS) as $file) {
                $filename=$file->getFilename();
                if ($file->isLink() || !$file->isFile()) {
                    throw new RuntimeException('Neispravna datoteka F2 transakcije.');
                }
                if (preg_match('/^\.pending-[a-f0-9]{32}$/D',$filename)) {
                    continue;
                }
                if (!in_array($filename,['request.xml','response.xml','result.json'],true)) {
                    throw new RuntimeException('Nepoznat zapis F2 transakcije.');
                }
                $bytes=$this->read($file->getPathname());
                if ($bytes===null) {
                    throw new RuntimeException('F2 zapis nestao je tijekom inventure.');
                }
                $records[$filename]=hash('sha256',$bytes);
            }
            ksort($records);
            $result[$name]=$records;
        }
        ksort($result);
        return $result;
    }

    /**
     * Offline copy-and-verify migration. All fiscalization workers MUST be stopped.
     * Source remains frozen and unchanged except for its durable migration marker.
     * Same source/target and keys can resume an interrupted copy.
     */
    public static function migrateOffline(string $sourceDirectory,?string $sourceKey,string $targetDirectory,string $targetKey): array
    {
        $source=new self($sourceDirectory,$sourceKey,true);
        $target=new self($targetDirectory,$targetKey);
        $s=$source->directory;
        $t=$target->directory;
        if ($s===$t || str_starts_with($s,$t.DIRECTORY_SEPARATOR) || str_starts_with($t,$s.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Migracija zahtijeva odvojene privatne direktorije.');
        }
        // Authenticate a previously migrated source before bypassing its runtime guards.
        $source->assertReady();
        if ($source->markerExists('.key-check') && $source->read($s.'/.key-check')!=='Brendigo F2 journal key v1') {
            throw new RuntimeException('Izvorni ključ dnevnika nije potvrđen.');
        }
        $source->maintenance=true;
        $target->maintenance=true;
        $inventory=$source->inventory();
        $identity=hash('sha256',"Brendigo F2 migration v1\0".$s."\0".$t."\0".json_encode($inventory,JSON_THROW_ON_ERROR));
        if ($source->markerExists('.migration-out')) {
            if (file_get_contents($s.'/.migration-out')!==$identity) {
                throw new RuntimeException('Izvor je zamrznut za drugu migraciju ili je izmijenjen.');
            }
        } else {
            // Do not freeze the source for an unrelated/nonempty destination.
            if (iterator_count(new \FilesystemIterator($t,\FilesystemIterator::SKIP_DOTS))!==0) {
                throw new RuntimeException('Ciljni dnevnik mora biti prazan.');
            }
            $source->publishBytes($s,'.migration-out',$identity);
        }
        $source->syncDirectory($s);
        if (!$target->markerExists('.migration-in')) {
            // Only empty target or an orphaned unpublished temporary marker is acceptable.
            foreach (new \FilesystemIterator($t,\FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->isLink() || !$entry->isFile() || !preg_match('/^\.pending-[a-f0-9]{32}$/D',$entry->getFilename())) {
                    throw new RuntimeException('Ciljni dnevnik nije spreman za migraciju.');
                }
            }
            $target->publish($t,'.migration-in',$identity);
        }
        if ($target->read($t.'/.migration-in')!==$identity || $target->markerExists('.migration-out')) {
            throw new RuntimeException('Cilj pripada drugoj migraciji.');
        }
        if ($target->markerExists('.migration-complete') && (!$target->markerExists('.key-check') || $target->read($t.'/.key-check')!=='Brendigo F2 journal key v1')) {
            throw new RuntimeException('Nedostaje potvrda ključa dovršenog dnevnika.');
        }
        $target->ensureKey();
        $existing=$target->inventory();
        foreach ($existing as $name=>$records) {
            if (!array_key_exists($name,$inventory) || array_diff_assoc($records,$inventory[$name])!==[]) {
                throw new RuntimeException('Cilj sadrži neočekivane ili izmijenjene zapise.');
            }
        }
        // A completed target must never be repaired or rewritten by a repeated migration.
        if ($target->markerExists('.migration-complete')) {
            if ($target->read($t.'/.migration-complete')!==$identity || $existing!==$inventory) {
                throw new RuntimeException('Dovršeni cilj više nije identičan migraciji.');
            }
        } else {
            foreach ($inventory as $name=>$records) {
                $dir=$t.DIRECTORY_SEPARATOR.$name;
                if (!array_key_exists($name,$existing)) {
                    if (!@mkdir($dir,0700)) {
                        throw new RuntimeException('Rezervacija nije prenesena.');
                    }
                    $target->syncDirectory($t);
                }
                foreach ($records as $filename=>$hash) {
                    $bytes=$source->read($s.DIRECTORY_SEPARATOR.$name.DIRECTORY_SEPARATOR.$filename);
                    if ($bytes===null || !hash_equals($hash,hash('sha256',$bytes))) {
                        throw new RuntimeException('Izvor se promijenio tijekom migracije.');
                    }
                    if (!isset($existing[$name][$filename])) {
                        $target->publish($dir,$filename,$bytes);
                    }
                }
                $target->syncDirectory($dir);
            }
            if ($target->inventory()!==$inventory || $source->inventory()!==$inventory) {
                throw new RuntimeException('Završna inventura migracije nije usklađena.');
            }
            $target->publish($t,'.migration-complete',$identity);
        }
        $target->syncDirectory($t);
        return ['reservations'=>count($inventory),'records'=>array_sum(array_map('count',$inventory)),'state'=>'ready'];
    }

}
