<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\CertificateRevocationPolicy;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use PHPUnit\Framework\TestCase;

final class CertificateRevocationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir=sys_get_temp_dir().'/brendigo-crl-'.bin2hex(random_bytes(16));
        mkdir($this->dir,0700);
        $proc=proc_open(['/bin/bash',__DIR__.'/fixtures/generate-crl.sh',$this->dir],
            [0=>['file','/dev/null','r'],1=>['file',$this->dir.'/out.log','w'],2=>['file',$this->dir.'/err.log','w']],$pipes);
        self::assertIsResource($proc);
        self::assertSame(0,proc_close($proc),file_get_contents($this->dir.'/err.log')?:'');
    }

    protected function tearDown(): void
    {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function policy(string $crl='current.crl.pem'): CertificateRevocationPolicy
    {
        return new CertificateRevocationPolicy('/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),file_get_contents($this->dir.'/'.$crl));
    }

    public function testValidChainAndSignedCrl(): void
    {
        $pem=file_get_contents($this->dir.'/valid.pem');
        $this->policy()->assertValid($pem);
        self::assertSame([$pem],(new FiscalResponsePolicy([$pem],$this->policy()))->activeCertificates());
    }

    public function testRevokedLeafRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->policy()->assertValid(file_get_contents($this->dir.'/revoked.pem'));
    }

    public function testExpiredCrlRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->policy('expired.crl.pem')->assertValid(file_get_contents($this->dir.'/valid.pem'));
    }

    public function testMissingCrlRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new CertificateRevocationPolicy('/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),'');
    }

    public function testRevokedCisFiltered(): void
    {
        $valid=file_get_contents($this->dir.'/valid.pem');
        $revoked=file_get_contents($this->dir.'/revoked.pem');
        self::assertSame([$valid],(new FiscalResponsePolicy([$valid,$revoked],$this->policy()))->activeCertificates());
    }
    public function testModifiedCrlSignatureRejected(): void
    {
        $pem=file_get_contents($this->dir.'/current.crl.pem');
        $der=base64_decode(preg_replace('/-----BEGIN X509 CRL-----|-----END X509 CRL-----|\s+/','',$pem),true);
        self::assertIsString($der);
        $last=strlen($der)-1;
        $der[$last]=chr(ord($der[$last])^1);
        $modified="-----BEGIN X509 CRL-----\n".chunk_split(base64_encode($der),64,"\n")."-----END X509 CRL-----\n";
        $policy=new CertificateRevocationPolicy('/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),$modified);
        $this->expectException(RuntimeException::class);
        $policy->assertValid(file_get_contents($this->dir.'/valid.pem'));
    }
    private function ocsp(): \Brendigo\Fiskalizacija\OcspResponseVerifier
    {
        return new \Brendigo\Fiskalizacija\OcspResponseVerifier('/usr/bin/openssl',$this->policy(),file_get_contents($this->dir.'/root.pem'));
    }

    public function testSignedOcspGoodAccepted(): void
    {
        $this->ocsp()->assertGood(file_get_contents($this->dir.'/valid.pem'),file_get_contents($this->dir.'/root.pem'),file_get_contents($this->dir.'/valid.ocsp.der'));
        self::assertTrue(true);
    }

    public function testOcspForDifferentCertificateRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->ocsp()->assertGood(file_get_contents($this->dir.'/valid.pem'),file_get_contents($this->dir.'/root.pem'),file_get_contents($this->dir.'/revoked.ocsp.der'));
    }

    public function testTamperedOcspRejected(): void
    {
        $der=file_get_contents($this->dir.'/valid.ocsp.der');
        $der=substr($der,0,-1);
        $this->expectException(RuntimeException::class);
        $this->ocsp()->assertGood(file_get_contents($this->dir.'/valid.pem'),file_get_contents($this->dir.'/root.pem'),$der);
    }
    private function answerNonce(string $request): string
    {
        file_put_contents($this->dir.'/request.der',$request);
        [$exit,$out,$err]=\Brendigo\Fiskalizacija\PkiProcess::run(['/usr/bin/openssl','ocsp',
            '-index',$this->dir.'/index.txt','-rsigner',$this->dir.'/root.pem','-rkey',$this->dir.'/root.key',
            '-CA',$this->dir.'/root.pem','-reqin',$this->dir.'/request.der','-nmin','10','-respout',$this->dir.'/response.der']);
        self::assertSame(0,$exit,$err);
        return file_get_contents($this->dir.'/response.der');
    }

    public function testRealNonceRoundTripAndDifferentRequestRejected(): void
    {
        $leaf=file_get_contents($this->dir.'/valid.pem');
        $issuer=file_get_contents($this->dir.'/root.pem');
        $verifier=$this->ocsp();
        $request=$verifier->createRequest($leaf,$issuer);
        $response=$this->answerNonce($request);
        $verifier->assertMatchingNonce($request,$response,$issuer);
        $verifier->assertGood($leaf,$issuer,$response);
        $other=$verifier->createRequest($leaf,$issuer);
        self::assertNotSame($request,$other);
        $this->expectException(RuntimeException::class);
        $verifier->assertMatchingNonce($other,$response,$issuer);
    }

    public function testMissingResponseNonceRejected(): void
    {
        $leaf=file_get_contents($this->dir.'/valid.pem');
        $issuer=file_get_contents($this->dir.'/root.pem');
        $verifier=$this->ocsp();
        $this->expectException(RuntimeException::class);
        $verifier->assertMatchingNonce($verifier->createRequest($leaf,$issuer),file_get_contents($this->dir.'/valid.ocsp.der'),$issuer);
    }

    public function testPrivatePkiDestinationRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new \Brendigo\Fiskalizacija\ApprovedPkiEndpoint('https://pki.example.com/ocsp','127.0.0.1');
    }
    private function store(): \Brendigo\Fiskalizacija\CrlRefreshStore
    {
        $path=$this->dir.'/store';
        if (!is_dir($path)) { mkdir($path,0700); }
        return new \Brendigo\Fiskalizacija\CrlRefreshStore($path,'/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'));
    }

    public function testCrlStoreRejectsRollbackAcrossInstances(): void
    {
        $old=file_get_contents($this->dir.'/current.crl.der');
        $new=file_get_contents($this->dir.'/newer.crl.der');
        $first=$this->store();
        $first->accept($old);
        $meta=$first->accept($new);
        self::assertSame($meta,$this->store()->accept($new));
        try {
            $this->store()->accept($old);
            self::fail('Starija lista ne smije prepisati noviju.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('rollback',$e->getMessage());
        }
        self::assertSame($new,file_get_contents($this->dir.'/store/current.der'));
        $policy=new CertificateRevocationPolicy('/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),$this->store()->currentPem());
        $policy->assertValid(file_get_contents($this->dir.'/valid.pem'));
    }

    public function testCrlStoreRejectsNonRegularLockPath(): void
    {
        $store=$this->store();
        $path=$this->dir.'/store/.lock';
        mkdir($path,0700);
        try {
            $store->currentMetadata();
            self::fail('Direktorij se ne smije koristiti kao CRL lock.');
        } catch (RuntimeException $e) {
            self::assertSame('Neispravan CRL lock.',$e->getMessage());
        } finally {
            rmdir($path);
        }
        self::assertNull($store->currentMetadata());
    }

    public function testLocalAndExternalMonotonicRulesRejectConflictingMetadata(): void
    {
        $old=['number'=>'f','from'=>100,'until'=>200,'sha256'=>str_repeat('a',64)];
        $new=['number'=>'10','from'=>101,'until'=>201,'sha256'=>str_repeat('b',64)];
        \Brendigo\Fiskalizacija\PkiAnchorProtocol::assertAdvance($old,$old);
        \Brendigo\Fiskalizacija\PkiAnchorProtocol::assertAdvance($old,$new);
        foreach ([
            [$new,$old],
            [$old,array_replace($old,['until'=>201])],
            [$old,array_replace($new,['from'=>99])],
            [$old,array_replace($old,['sha256'=>str_repeat('c',64)])],
        ] as [$previous,$candidate]) {
            try {
                \Brendigo\Fiskalizacija\PkiAnchorProtocol::assertAdvance($previous,$candidate);
                self::fail('Konflikt ili rollback PKI zapisa mora biti odbijen.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('rollback ili konflikt',$e->getMessage());
            }
        }
    }

    public function testCrlStoreRejectsExpiredAndTamperedSnapshots(): void
    {
        $store=$this->store();
        $valid=file_get_contents($this->dir.'/current.crl.der');
        $store->accept($valid);
        $bad=$valid;
        $last=strlen($bad)-1;
        $bad[$last]=chr(ord($bad[$last])^1);
        foreach ([$bad,file_get_contents($this->dir.'/expired.crl.der')] as $candidate) {
            try {
                $store->accept($candidate);
                self::fail('Nevaljana lista ne smije postati aktivna.');
            } catch (RuntimeException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        self::assertSame($valid,file_get_contents($this->dir.'/store/current.der'));
    }
    public function testSchedulerSkipsCurrentSignedListAcrossInstances(): void
    {
        $store=$this->store();
        $store->accept(file_get_contents($this->dir.'/current.crl.der'));
        $scheduler=new \Brendigo\Fiskalizacija\PkiRefreshScheduler(['issuer'=>[
            'store'=>$this->store(),
            'endpoint'=>new \Brendigo\Fiskalizacija\ApprovedPkiEndpoint('https://pki.example.com/list.crl','8.8.8.8'),
        ]],60);
        self::assertSame('current',$scheduler->tick()['issuer']['state']);
    }

    public function testSchedulerOptInRecoversCheckpointWithoutNetwork(): void
    {
        $cache=$this->dir.'/cache'; $floor=$this->dir.'/floor';
        mkdir($cache,0700); mkdir($floor,0700);
        $store=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),$floor);
        $old=file_get_contents($this->dir.'/current.crl.der');
        $new=file_get_contents($this->dir.'/newer.crl.der');
        $store->enrollCheckpoint($old);
        $store->accept($new);
        file_put_contents($cache.'/current.der',$old);
        $sources=['issuer'=>['store'=>$store,'endpoint'=>new \Brendigo\Fiskalizacija\ApprovedPkiEndpoint('https://pki.example.com/list.crl','8.8.8.8')]];
        self::assertSame(['state'=>'failed'],(new \Brendigo\Fiskalizacija\PkiRefreshScheduler($sources,60))->tick()['issuer']);
        self::assertSame($old,file_get_contents($cache.'/current.der'));
        $result=(new \Brendigo\Fiskalizacija\PkiRefreshScheduler($sources,60,true))->tick()['issuer'];
        self::assertSame('current',$result['state']);
        self::assertTrue($result['recovered']);
        self::assertSame($new,file_get_contents($cache.'/current.der'));
        self::assertSame($new,file_get_contents($floor.'/current.der'));
        file_put_contents($floor.'/current.der',$old);
        self::assertSame(['state'=>'failed'],(new \Brendigo\Fiskalizacija\PkiRefreshScheduler($sources,60,true))->tick()['issuer']);
        self::assertSame($new,file_get_contents($cache.'/current.der'));
        unlink($floor.'/current.der');
        self::assertSame(['state'=>'failed'],(new \Brendigo\Fiskalizacija\PkiRefreshScheduler($sources,60,true))->tick()['issuer']);
        self::assertFileDoesNotExist($floor.'/current.der');
    }

    public function testAnchorProtocolRejectsOversizedAndNonObjectInput(): void
    {
        $data=['version'=>1,'stream'=>'issuer'];
        self::assertSame($data,\Brendigo\Fiskalizacija\PkiAnchorProtocol::decode(\Brendigo\Fiskalizacija\PkiAnchorProtocol::json($data)));
        foreach (['[]','[1,2]','null','"text"','{',str_repeat(' ',8192).'{"version":1}'] as $bad) {
            try {
                \Brendigo\Fiskalizacija\PkiAnchorProtocol::decode($bad);
                self::fail('Neispravan PKI protokol mora biti odbijen.');
            } catch (RuntimeException $e) {
                self::assertSame('Neispravan PKI protokol.',$e->getMessage());
            }
        }
    }

    public function testLivePolicyRejectsUnconfiguredCertificateBeforeNetwork(): void
    {
        $store=$this->store();
        $store->accept(file_get_contents($this->dir.'/current.crl.der'));
        $leaf=file_get_contents($this->dir.'/valid.pem');
        $issuer=file_get_contents($this->dir.'/root.pem');
        $policy=new \Brendigo\Fiskalizacija\LivePkiPolicy('/usr/bin/openssl',$issuer,[$store],[
            openssl_x509_fingerprint($leaf,'sha256')=>['issuer'=>$issuer,'endpoint'=>new \Brendigo\Fiskalizacija\ApprovedPkiEndpoint('https://pki.example.com/ocsp','8.8.8.8')],
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OCSP responder');
        $policy->assertValid(file_get_contents($this->dir.'/revoked.pem'));
    }

    public function testStaticCrlPolicyDoesNotSatisfyLiveTransport(): void
    {
        $leaf=file_get_contents($this->dir.'/valid.pem');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OCSP/CRL');
        (new FiscalResponsePolicy([$leaf],$this->policy()))->requireLiveRevocation();
    }
    public function testRefreshCliUsesPersistedSchedule(): void
    {
        $this->store()->accept(file_get_contents($this->dir.'/current.crl.der'));
        $config=$this->dir.'/pki-config.php';
        $code='<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).'; '
            .'$store=new \Brendigo\Fiskalizacija\CrlRefreshStore('.var_export($this->dir.'/store',true).', "/usr/bin/openssl", file_get_contents('.var_export($this->dir.'/root.pem',true).')); '
            .'return new \Brendigo\Fiskalizacija\PkiRefreshScheduler(["issuer"=>["store"=>$store,"endpoint"=>new \Brendigo\Fiskalizacija\ApprovedPkiEndpoint("https://pki.example.com/list.crl","8.8.8.8")]],60);';
        file_put_contents($config,$code);
        chmod($config,0600);
        [$exit,$out,$err]=\Brendigo\Fiskalizacija\PkiProcess::run([PHP_BINARY,dirname(__DIR__).'/scripts/pki-refresh.php',$config]);
        self::assertSame(0,$exit,$err);
        self::assertSame('current',json_decode($out,true,512,JSON_THROW_ON_ERROR)['issuer']['state']);
        [$exit,$out,$err]=\Brendigo\Fiskalizacija\PkiProcess::run([PHP_BINARY,dirname(__DIR__).'/scripts/pki-refresh.php','relative.php']);
        self::assertSame(2,$exit);
    }
    public function testIndependentCheckpointRejectsRestoredCacheAndRecovers(): void
    {
        $cache=$this->dir.'/cache'; $floor=$this->dir.'/floor';
        mkdir($cache,0700); mkdir($floor,0700);
        $issuer=file_get_contents($this->dir.'/root.pem');
        $old=file_get_contents($this->dir.'/current.crl.der');
        $new=file_get_contents($this->dir.'/newer.crl.der');
        $store=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',$issuer,$floor);
        $store->enrollCheckpoint($old);
        $store->accept($new);
        file_put_contents($cache.'/current.der',$old);
        $reopened=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',$issuer,$floor);
        try {
            $reopened->currentPem();
            self::fail('Vraćeni cache mora biti odbijen.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('kontrolnoj pohrani',$e->getMessage());
        }
        $reopened->recoverCheckpoint();
        self::assertSame($new,file_get_contents($cache.'/current.der'));
        self::assertSame($new,file_get_contents($floor.'/current.der'));
        unlink($cache.'/current.der');
        $reopened->recoverCheckpoint();
        self::assertSame($new,file_get_contents($cache.'/current.der'));
        $this->expectException(RuntimeException::class);
        $reopened->accept($old);
    }

    public function testCheckpointDeletionDoesNotSilentlyEnrollCache(): void
    {
        $cache=$this->dir.'/cache'; $floor=$this->dir.'/floor';
        mkdir($cache,0700); mkdir($floor,0700);
        $issuer=file_get_contents($this->dir.'/root.pem');
        $old=file_get_contents($this->dir.'/current.crl.der');
        $store=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',$issuer,$floor);
        $store->enrollCheckpoint($old);
        unlink($floor.'/current.der');
        $this->expectException(RuntimeException::class);
        $store->accept($old);
    }

    public function testRestoredOlderCheckpointCannotOverwriteNewerCache(): void
    {
        $cache=$this->dir.'/cache'; $floor=$this->dir.'/floor';
        mkdir($cache,0700); mkdir($floor,0700);
        $store=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',file_get_contents($this->dir.'/root.pem'),$floor);
        $old=file_get_contents($this->dir.'/current.crl.der');
        $new=file_get_contents($this->dir.'/newer.crl.der');
        $store->enrollCheckpoint($old);
        $store->accept($new);
        file_put_contents($floor.'/current.der',$old);
        $this->expectException(RuntimeException::class);
        $store->recoverCheckpoint();
    }
    public static function tlsScenarios(): array
    {
        return ['signed staple'=>[true], 'missing staple'=>[false]];
    }

    /** @dataProvider tlsScenarios */
    public function testStrictTlsHandshakeWithStapledResponseAndCrl(bool $staple): void
    {
        $store=$this->store();
        $store->accept(file_get_contents($this->dir.'/current.crl.der'));
        $policy=new \Brendigo\Fiskalizacija\TlsRevocationPolicy(file_get_contents($this->dir.'/root.pem'),[$store]);
        // A loopback-only TLS server uses a real signed OCSP response and real CA.
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
        self::assertIsResource($socket,$error);
        $address=stream_socket_get_name($socket,false);
        $port=(int)substr(strrchr($address,':'),1);
        fclose($socket);
        $command=['/usr/bin/openssl','s_server','-accept','127.0.0.1:'.$port,
            '-cert',$this->dir.'/valid.pem','-cert_chain',$this->dir.'/root.pem','-key',$this->dir.'/valid.key','-www','-quiet'];
        if ($staple) {
            array_push($command,'-status_file',$this->dir.'/valid.ocsp.der');
        }
        $process=proc_open($command,[0=>['pipe','r'],1=>['file',$this->dir.'/tls-out.log','w'],2=>['file',$this->dir.'/tls-err.log','w']],$pipes);
        self::assertIsResource($process);
        try {
            $ready=false;
            for ($i=0;$i<100;$i++) {
                $probe=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0.1);
                if (is_resource($probe)) {
                    fclose($probe);
                    $ready=true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready);
            $ch=curl_init('https://valid:'.$port.'/');
            $ctx=$policy->prepare();
            try {
                self::assertTrue(curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>['valid:'.$port.':127.0.0.1'],
                    CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5]));
                $ctx->apply($ch);
                $body=curl_exec($ch);
                if ($staple) {
                    self::assertNotFalse($body,curl_error($ch));
                    self::assertSame(200,curl_getinfo($ch,CURLINFO_HTTP_CODE));
                } else {
                    self::assertFalse($body);
                    self::assertSame(91,curl_errno($ch));
                    self::assertSame(0,curl_getinfo($ch,CURLINFO_HTTP_CODE));
                }
            } finally {
                curl_close($ch);
                $ctx->close();
            }
        } finally {
            fclose($pipes[0]);
            proc_terminate($process,9);
            proc_close($process);
        }
    }
    public function testExternalAuthorityRejectsRestoringBothLocalCopies(): void
    {
        $cache=$this->dir.'/cache'; $floor=$this->dir.'/floor'; $remote=$this->dir.'/authority';
        mkdir($cache,0700); mkdir($floor,0700); mkdir($remote,0700);
        $issuer=file_get_contents($this->dir.'/root.pem');
        $old=file_get_contents($this->dir.'/current.crl.der');
        $new=file_get_contents($this->dir.'/newer.crl.der');
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertTrue(openssl_pkey_export($key,$pem));
        $public=openssl_pkey_get_details($key)['key'];
        $keyFile=$this->dir.'/anchor.key';
        file_put_contents($keyFile,$pem);
        chmod($keyFile,0600);
        $authority=new \Brendigo\Fiskalizacija\PkiAnchorAuthority($remote,'test-issuer',$pem);
        $seed=$this->store();
        $authority->initialize($seed->accept($old));
        $config=$this->dir.'/anchor-config.php';
        file_put_contents($config,'<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).'; return new \Brendigo\Fiskalizacija\PkiAnchorAuthority('
            .var_export($remote,true).', "test-issuer", file_get_contents('.var_export($keyFile,true).'));');
        chmod($config,0600);
        $external=new \Brendigo\Fiskalizacija\PkiExternalAnchor([PHP_BINARY,dirname(__DIR__).'/scripts/pki-anchor.php',$config],'test-issuer',$public);
        $store=new \Brendigo\Fiskalizacija\CrlRefreshStore($cache,'/usr/bin/openssl',$issuer,$floor,$external);
        $store->enrollCheckpoint($old);
        $meta=$store->accept($new);
        self::assertSame($meta,$external->read());
        file_put_contents($cache.'/current.der',$old);
        file_put_contents($floor.'/current.der',$old);
        try {
            $store->currentPem();
            self::fail('Istodobni lokalni rollback mora biti odbijen.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('vanjskom PKI sidru',$e->getMessage());
        }
        $store->recoverExternal($new);
        self::assertSame($meta,$store->currentMetadata());
        try {
            $external->advance($seed->currentMetadata());
            self::fail('Vanjski autoritet ne smije vratiti staru granicu.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Vanjsko PKI sidro',$e->getMessage());
        }
        unlink($remote.'/floor.json');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Vanjsko PKI sidro nije dostupno');
        $store->currentPem();
    }

    public function testAuthorityAuthenticatesPersistedFloorAndRejectsTampering(): void
    {
        $remote=$this->dir.'/authority';
        mkdir($remote,0700);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertTrue(openssl_pkey_export($key,$pem));
        $meta=$this->store()->accept(file_get_contents($this->dir.'/current.crl.der'));
        $authority=new \Brendigo\Fiskalizacija\PkiAnchorAuthority($remote,'test-issuer',$pem);
        $authority->initialize($meta);
        $path=$remote.'/floor.json';
        $original=file_get_contents($path);
        $request=base64_encode(\Brendigo\Fiskalizacija\PkiAnchorProtocol::json([
            'version'=>1,'stream'=>'test-issuer','nonce'=>str_repeat('a',64),'action'=>'read','metadata'=>null]));
        $reopened=new \Brendigo\Fiskalizacija\PkiAnchorAuthority($remote,'test-issuer',$pem);
        self::assertNotSame('',$reopened->respond($request));
        $envelope=json_decode($original,true,8,JSON_THROW_ON_ERROR);
        $body=json_decode(base64_decode($envelope['body'],true),true,8,JSON_THROW_ON_ERROR);
        $body['metadata']['number']='0';
        $envelope['body']=base64_encode(json_encode($body,JSON_THROW_ON_ERROR));
        file_put_contents($path,json_encode($envelope,JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Potpis trajne PKI granice nije potvrđen.');
        $reopened->respond($request);
    }

    public function testLegacyAuthorityMigrationRequiresIndependentExactMetadata(): void
    {
        $remote=$this->dir.'/authority';
        mkdir($remote,0700);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertTrue(openssl_pkey_export($key,$pem));
        $meta=$this->store()->accept(file_get_contents($this->dir.'/current.crl.der'));
        $path=$remote.'/floor.json';
        $legacy=\Brendigo\Fiskalizacija\PkiAnchorProtocol::json(['stream'=>'test-issuer','metadata'=>$meta]);
        file_put_contents($path,$legacy);
        chmod($path,0600);
        $authority=new \Brendigo\Fiskalizacija\PkiAnchorAuthority($remote,'test-issuer',$pem);
        $request=base64_encode(\Brendigo\Fiskalizacija\PkiAnchorProtocol::json([
            'version'=>1,'stream'=>'test-issuer','nonce'=>str_repeat('a',64),'action'=>'read','metadata'=>null]));
        foreach ([
            static fn()=>$authority->respond($request),
            static fn()=>$authority->migrateLegacy(array_replace($meta,['sha256'=>str_repeat('0',64)])),
        ] as $operation) {
            try {
                $operation();
                self::fail('Nepotvrđeni stari zapis ne smije biti prihvaćen.');
            } catch (RuntimeException $e) {
                self::assertSame($legacy,file_get_contents($path));
            }
        }
        $authority->migrateLegacy($meta);
        $response=json_decode($authority->respond($request),true,8,JSON_THROW_ON_ERROR);
        $body=json_decode(base64_decode($response['body'],true),true,8,JSON_THROW_ON_ERROR);
        self::assertSame($meta,$body['metadata']);
        $this->expectException(RuntimeException::class);
        $authority->migrateLegacy($meta);
    }

    public function testExternalAuthorityRejectsReplayAndWrongSigner(): void
    {
        $remote=$this->dir.'/authority';
        mkdir($remote,0700);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertTrue(openssl_pkey_export($key,$pem));
        $authority=new \Brendigo\Fiskalizacija\PkiAnchorAuthority($remote,'test-issuer',$pem);
        $authority->initialize($this->store()->accept(file_get_contents($this->dir.'/current.crl.der')));
        $request=base64_encode(\Brendigo\Fiskalizacija\PkiAnchorProtocol::json(['version'=>1,'stream'=>'test-issuer','nonce'=>str_repeat('a',64),'action'=>'read','metadata'=>null]));
        $response=$authority->respond($request);
        $replay=$this->dir.'/replay.php';
        file_put_contents($replay,'<?php echo '.var_export($response,true).';');
        $client=new \Brendigo\Fiskalizacija\PkiExternalAnchor([PHP_BINARY,$replay],'test-issuer',openssl_pkey_get_details($key)['key']);
        $wrongKey=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $wrong=new \Brendigo\Fiskalizacija\PkiExternalAnchor([PHP_BINARY,$replay],'test-issuer',openssl_pkey_get_details($wrongKey)['key']);
        try {
            $wrong->read();
            self::fail('Pogrešan ključ autoriteta mora biti odbijen.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Potpis vanjskog PKI sidra',$e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ne pripada zahtjevu');
        $client->read();
    }
}
