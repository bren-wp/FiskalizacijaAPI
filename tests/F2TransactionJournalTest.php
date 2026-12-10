<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2ReplayJournal;
use Brendigo\Fiskalizacija\F2ReportingBuilder;
use PHPUnit\Framework\TestCase;

final class F2TransactionJournalTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path=sys_get_temp_dir().'/brendigo-tx-'.bin2hex(random_bytes(16));
        mkdir($this->path,0700);
    }

    protected function tearDown(): void
    {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
        }
        rmdir($this->path);
    }

    private function credentials(): array
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        return [$key,$pem];
    }

    private function request(string $id='tx-1'): string
    {
        [$key,$pem]=$this->credentials();
        return F2ReportingBuilder::authorizations(null,$id,$key,$pem);
    }

    public function testUnknownOutcomeSurvivesReconstruction(): void
    {
        $soap=$this->request();
        (new F2ReplayJournal($this->path,str_repeat('k',32)))->begin('EDUC','tx-1',$soap);
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        self::assertSame(['state'=>'unknown','requestXml'=>$soap,'candidateResponseXml'=>null],$journal->recover('EDUC','tx-1'));
        $this->expectException(RuntimeException::class);
        $journal->begin('EDUC','tx-1',$soap);
    }

    public function testCandidateDoesNotBecomeAcceptedUntilRecorded(): void
    {
        [$key,$cert]=$this->credentials();
        $soap=F2ReportingBuilder::authorizations(null,'tx-1',$key,$cert);
        $ns='http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
        $now=(new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb')))->format('Y-m-d\TH:i:s').'.0000';
        $xml='<f:OvlastenjaFiskalizacijeOdgovor xmlns:f="'.$ns.'" f:id="response-1"><f:datumVrijemeSlanja>'.$now.'</f:datumVrijemeSlanja><f:ovlasteniOib>11111111119</f:ovlasteniOib></f:OvlastenjaFiskalizacijeOdgovor>';
        $response=\Brendigo\Fiskalizacija\F2XadesSigner::sign($xml,$key,$cert);
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->begin('EDUC','tx-1',$soap);
        $journal->recordResponse('EDUC','tx-1',$response);
        self::assertSame('unknown',(new F2ReplayJournal($this->path,str_repeat('k',32)))->recover('EDUC','tx-1')['state']);
        $client=new \Brendigo\Fiskalizacija\F2SoapClient(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$cert]),'EDUC',false,$journal);
        $result=$client->authenticateResponse($response,\Brendigo\Fiskalizacija\F2SoapClient::requestContext($soap));
        $journal->complete('EDUC','tx-1',$result);
        $recovered=(new F2ReplayJournal($this->path,str_repeat('k',32)))->recover('EDUC','tx-1');
        self::assertSame('recorded',$recovered['state']);
        self::assertSame($soap,$recovered['requestXml']);
        self::assertSame($response,$recovered['responseXml']);
        self::assertSame(['11111111119'],$recovered['result']['authorizedOibs']);
        $this->expectException(RuntimeException::class);
        $journal->complete('EDUC','tx-1',$result);
    }

    public function testAbruptProcessTerminationPreservesReservedRequest(): void
    {
        $soap=$this->request();
        $code='require $argv[1]; $xml=stream_get_contents(STDIN); '
            .'(new \Brendigo\Fiskalizacija\F2ReplayJournal($argv[2],str_repeat(chr(107),32)))->begin("EDUC","tx-1",$xml); '
            .'echo "ready\n"; fflush(STDOUT); while (true) { sleep(1); }';
        $process=proc_open([PHP_BINARY,'-r',$code,dirname(__DIR__).'/vendor/autoload.php',$this->path],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        self::assertIsResource($process);
        try {
            $offset=0;
            while ($offset<strlen($soap)) {
                $n=fwrite($pipes[0],substr($soap,$offset));
                self::assertGreaterThan(0,$n);
                $offset+=$n;
            }
            fclose($pipes[0]);
            stream_set_timeout($pipes[1],10);
            self::assertSame("ready\n",fgets($pipes[1]));
        } finally {
            proc_terminate($process,9);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        self::assertSame('unknown',$journal->recover('EDUC','tx-1')['state']);
        self::assertSame($soap,$journal->recover('EDUC','tx-1')['requestXml']);
        $this->expectException(RuntimeException::class);
        $journal->begin('EDUC','tx-1',$soap);
    }

    public function testCorruptedRecordFailsClosed(): void
    {
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->begin('EDUC','tx-1',$this->request());
        $files=glob($this->path.'/*/request.xml');
        self::assertCount(1,$files);
        file_put_contents($files[0],'corrupt');
        $this->expectException(RuntimeException::class);
        $journal->recover('EDUC','tx-1');
    }

    public function testLegacyReservationIsPreserved(): void
    {
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->claim('EDUC','request','tx-1');
        self::assertSame('unknown',$journal->recover('EDUC','tx-1')['state']);
        $this->expectException(RuntimeException::class);
        $journal->begin('EDUC','tx-1',$this->request());
    }
    public function testEncryptedRecordsDoNotExposeXmlAndWrongKeyFails(): void
    {
        $soap=$this->request();
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->begin('EDUC','tx-1',$soap);
        $files=glob($this->path.'/*/request.xml');
        self::assertCount(1,$files);
        $raw=file_get_contents($files[0]);
        self::assertStringNotContainsString('OvlastenjaFiskalizacijeZahtjev',$raw);
        self::assertStringNotContainsString($soap,$raw);
        self::assertSame($soap,$journal->recover('EDUC','tx-1')['requestXml']);
        $this->expectException(RuntimeException::class);
        (new F2ReplayJournal($this->path,str_repeat('x',32)))->recover('EDUC','tx-1');
    }

    public function testCiphertextCannotBeCopiedToDifferentRecord(): void
    {
        $soap=$this->request();
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->begin('EDUC','tx-1',$soap);
        $file=glob($this->path.'/*/request.xml')[0];
        copy($file,dirname($file).'/response.xml');
        $this->expectException(RuntimeException::class);
        $journal->recover('EDUC','tx-1');
    }

    public function testMissingKeyDoesNotReserveRequest(): void
    {
        $journal=new F2ReplayJournal($this->path);
        try {
            $journal->begin('EDUC','tx-1',$this->request());
            self::fail('Mora zahtijevati ključ.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ključ šifriranja',$e->getMessage());
        }
        self::assertSame(['state'=>'not-found'],$journal->recover('EDUC','tx-1'));
    }

    public function testLegacyPlaintextRecoveryRequiresExplicitReadOnlyMode(): void
    {
        $soap=$this->request();
        $journal=new F2ReplayJournal($this->path);
        $journal->claim('EDUC','request','tx-1');
        $directory=glob($this->path.'/*')[0];
        file_put_contents($directory.'/request.xml',hash('sha256',$soap)."\n".$soap);
        $legacy=new F2ReplayJournal($this->path,null,true);
        self::assertSame($soap,$legacy->recover('EDUC','tx-1')['requestXml']);
        try {
            $legacy->claim('EDUC','request','other');
            self::fail('Oporavak mora biti read-only.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('samo za oporavak',$e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        (new F2ReplayJournal($this->path,str_repeat('k',32)))->recover('EDUC','tx-1');
    }
    public function testWrongKeyCannotStartAnotherTransaction(): void
    {
        (new F2ReplayJournal($this->path,str_repeat('k',32)))->begin('EDUC','tx-1',$this->request());
        $wrong=new F2ReplayJournal($this->path,str_repeat('x',32));
        try {
            $wrong->begin('EDUC','tx-2',$this->request('tx-2'));
            self::fail('Pogrešan ključ ne smije otvoriti novu transakciju.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Autentifikacija',$e->getMessage());
        }
        self::assertSame(['state'=>'not-found'],$wrong->recover('EDUC','tx-2'));
        $correct=new F2ReplayJournal($this->path,str_repeat('k',32));
        $correct->begin('EDUC','tx-2',$this->request('tx-2'));
        self::assertSame('unknown',$correct->recover('EDUC','tx-2')['state']);
    }

    public function testModifiedCiphertextFailsAuthentication(): void
    {
        $journal=new F2ReplayJournal($this->path,str_repeat('k',32));
        $journal->begin('EDUC','tx-1',$this->request());
        $file=glob($this->path.'/*/request.xml')[0];
        $raw=file_get_contents($file);
        $raw[40]=chr(ord($raw[40])^1);
        file_put_contents($file,$raw);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Autentifikacija');
        $journal->recover('EDUC','tx-1');
    }
    public function testOfflineMigrationPreservesLegacyAndEncryptedRecordsAndReservations(): void
    {
        $source=$this->path.'/source';
        $target=$this->path.'/target';
        $rotated=$this->path.'/rotated';
        mkdir($source,0700);
        mkdir($target,0700);
        mkdir($rotated,0700);
        $old=new F2ReplayJournal($source,str_repeat('k',32));
        $old->claim('EDUC','request','legacy');
        $legacy=$this->request('legacy');
        $legacyPath=$source.'/'.hash('sha256',"EDUC\0request\0legacy").'/request.xml';
        file_put_contents($legacyPath,hash('sha256',$legacy)."\n".$legacy);
        $soap=$this->request();
        $old->begin('EDUC','tx-1',$soap);
        $old->claim('PROD','server-id','reserved');
        $expected=['reservations'=>3,'records'=>2,'state'=>'ready'];
        self::assertSame($expected,F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32)));
        self::assertSame($expected,F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32)));
        $new=new F2ReplayJournal($target,str_repeat('n',32));
        self::assertSame($legacy,$new->recover('EDUC','legacy')['requestXml']);
        self::assertSame($soap,$new->recover('EDUC','tx-1')['requestXml']);
        self::assertStringNotContainsString($legacy,file_get_contents($target.'/'.hash('sha256',"EDUC\0request\0legacy").'/request.xml'));
        self::assertSame($legacy,(new F2ReplayJournal($source,str_repeat('k',32),true))->recover('EDUC','legacy')['requestXml']);
        foreach ([fn()=>$old->claim('EDUC','request','new'),fn()=>$new->claim('PROD','server-id','reserved'),fn()=>(new F2ReplayJournal($target,str_repeat('k',32)))->recover('EDUC','tx-1')] as $attempt) {
            try {
                $attempt();
                self::fail('Operacija mora biti odbijena.');
            } catch (RuntimeException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        self::assertSame($expected,F2ReplayJournal::migrateOffline($target,str_repeat('n',32),$rotated,str_repeat('r',32)));
        self::assertSame($soap,(new F2ReplayJournal($rotated,str_repeat('r',32)))->recover('EDUC','tx-1')['requestXml']);
    }

    public function testIncompleteMigrationBlocksRuntimeAndResumes(): void
    {
        $source=$this->path.'/source';
        $target=$this->path.'/target';
        mkdir($source,0700);
        mkdir($target,0700);
        $soap=$this->request();
        (new F2ReplayJournal($source,str_repeat('k',32)))->begin('EDUC','tx-1',$soap);
        F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32));
        // Recreate a pre-commit interruption at a durable record boundary.
        unlink($target.'/.migration-complete');
        unlink(glob($target.'/*/request.xml')[0]);
        $new=new F2ReplayJournal($target,str_repeat('n',32));
        try {
            $new->recover('EDUC','tx-1');
            self::fail('Nedovršeni cilj ne smije biti aktivan.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('migracija nije dovršena',$e->getMessage());
        }
        self::assertSame('ready',F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32))['state']);
        self::assertSame($soap,$new->recover('EDUC','tx-1')['requestXml']);
    }

    public function testMigrationRejectsCorruptLegacyWithoutFreezingSource(): void
    {
        $source=$this->path.'/source';
        $target=$this->path.'/target';
        mkdir($source,0700);
        mkdir($target,0700);
        $old=new F2ReplayJournal($source);
        $old->claim('EDUC','request','legacy');
        file_put_contents(glob($source.'/*')[0].'/request.xml','corrupt');
        try {
            F2ReplayJournal::migrateOffline($source,null,$target,str_repeat('n',32));
            self::fail('Oštećen zapis ne smije biti migriran.');
        } catch (RuntimeException $e) {
            self::assertFileDoesNotExist($source.'/.migration-out');
            self::assertFileDoesNotExist($target.'/.migration-in');
        }
    }
    public function testMigrationPreservesAuthenticatedRecordedResult(): void
    {
        $source=$this->path.'/source';
        $target=$this->path.'/target';
        mkdir($source,0700);
        mkdir($target,0700);
        [$key,$cert]=$this->credentials();
        $soap=F2ReportingBuilder::authorizations(null,'tx-1',$key,$cert);
        $ns='http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
        $now=(new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb')))->format('Y-m-d\TH:i:s').'.0000';
        $xml='<f:OvlastenjaFiskalizacijeOdgovor xmlns:f="'.$ns.'" f:id="response-1"><f:datumVrijemeSlanja>'.$now.'</f:datumVrijemeSlanja><f:ovlasteniOib>11111111119</f:ovlasteniOib></f:OvlastenjaFiskalizacijeOdgovor>';
        $response=\Brendigo\Fiskalizacija\F2XadesSigner::sign($xml,$key,$cert);
        $old=new F2ReplayJournal($source,str_repeat('k',32));
        $old->begin('EDUC','tx-1',$soap);
        $old->recordResponse('EDUC','tx-1',$response);
        $client=new \Brendigo\Fiskalizacija\F2SoapClient(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$cert]),'EDUC',false,$old);
        $result=$client->authenticateResponse($response,\Brendigo\Fiskalizacija\F2SoapClient::requestContext($soap));
        $old->complete('EDUC','tx-1',$result);
        $before=$old->recover('EDUC','tx-1');
        self::assertSame(['reservations'=>2,'records'=>3,'state'=>'ready'],F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32)));
        $new=new F2ReplayJournal($target,str_repeat('n',32));
        self::assertSame($before,$new->recover('EDUC','tx-1'));
        $this->expectException(RuntimeException::class);
        $new->claim('EDUC','response','response-1');
    }

    public function testMissingMigrationMarkerFailsClosed(): void
    {
        $source=$this->path.'/source';
        $target=$this->path.'/target';
        mkdir($source,0700);
        mkdir($target,0700);
        (new F2ReplayJournal($source,str_repeat('k',32)))->begin('EDUC','tx-1',$this->request());
        F2ReplayJournal::migrateOffline($source,str_repeat('k',32),$target,str_repeat('n',32));
        unlink($target.'/.migration-in');
        $this->expectException(RuntimeException::class);
        (new F2ReplayJournal($target,str_repeat('n',32)))->claim('EDUC','request','new');
    }
}
