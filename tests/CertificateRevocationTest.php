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
}
