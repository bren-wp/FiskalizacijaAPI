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

    private function request(): string
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        return F2ReportingBuilder::authorizations(null,'tx-1',$key,$pem);
    }

    public function testUnknownOutcomeSurvivesReconstruction(): void
    {
        $soap=$this->request();
        (new F2ReplayJournal($this->path))->begin('EDUC','tx-1',$soap);
        $journal=new F2ReplayJournal($this->path);
        self::assertSame(['state'=>'unknown','requestXml'=>$soap,'candidateResponseXml'=>null],$journal->recover('EDUC','tx-1'));
        $this->expectException(RuntimeException::class);
        $journal->begin('EDUC','tx-1',$soap);
    }

    public function testCandidateDoesNotBecomeAcceptedUntilRecorded(): void
    {
        $soap=$this->request();
        $journal=new F2ReplayJournal($this->path);
        $journal->begin('EDUC','tx-1',$soap);
        $journal->recordResponse('EDUC','tx-1','offline storage fixture');
        self::assertSame('unknown',(new F2ReplayJournal($this->path))->recover('EDUC','tx-1')['state']);
        $journal->complete('EDUC','tx-1',['localId'=>'tx-1','responseXml'=>'offline storage fixture','authorizedOibs'=>[]]);
        $recovered=(new F2ReplayJournal($this->path))->recover('EDUC','tx-1');
        self::assertSame('recorded',$recovered['state']);
        self::assertSame($soap,$recovered['requestXml']);
        self::assertSame('offline storage fixture',$recovered['responseXml']);
        $this->expectException(RuntimeException::class);
        $journal->complete('EDUC','tx-1',['localId'=>'tx-1','responseXml'=>'offline storage fixture']);
    }

    public function testCorruptedRecordFailsClosed(): void
    {
        $journal=new F2ReplayJournal($this->path);
        $journal->begin('EDUC','tx-1',$this->request());
        $files=glob($this->path.'/*/request.xml');
        self::assertCount(1,$files);
        file_put_contents($files[0],'corrupt');
        $this->expectException(RuntimeException::class);
        $journal->recover('EDUC','tx-1');
    }

    public function testLegacyReservationIsPreserved(): void
    {
        $journal=new F2ReplayJournal($this->path);
        $journal->claim('EDUC','request','tx-1');
        self::assertSame('unknown',$journal->recover('EDUC','tx-1')['state']);
        $this->expectException(RuntimeException::class);
        $journal->begin('EDUC','tx-1',$this->request());
    }
}
