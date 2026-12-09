<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2XadesSigner;
use Brendigo\Fiskalizacija\F2XadesVerifier;
use PHPUnit\Framework\TestCase;

final class F2XadesTest extends TestCase
{
    private function credentials(): array
    {
        $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr = openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert = openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        return [$key,$pem];
    }

    private function xml(): string
    {
        return '<f:OvlastenjaFiskalizacijeZahtjev xmlns:f="http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje" f:id="request-1"><f:Zaglavlje><f:datumVrijemeSlanja>2026-12-09T12:00:00+01:00</f:datumVrijemeSlanja></f:Zaglavlje><f:oib>11111111119</f:oib></f:OvlastenjaFiskalizacijeZahtjev>';
    }

    public function testRealSignedSchemaValidRequest(): void
    {
        [$key,$pem] = $this->credentials();
        $soap = F2XadesSigner::sign($this->xml(),$key,$pem);
        F2XadesVerifier::verify($soap,$pem);
        self::assertStringContainsString('SigningCertificateV2',$soap);
        self::assertStringContainsString('SignedProperties',$soap);
    }

    public function testTamperedBodyRejected(): void
    {
        [$key,$pem] = $this->credentials();
        $soap = F2XadesSigner::sign($this->xml(),$key,$pem);
        $this->expectException(RuntimeException::class);
        F2XadesVerifier::verify(str_replace('11111111119','22222222228',$soap),$pem);
    }

    public function testTamperedPropertiesRejected(): void
    {
        [$key,$pem] = $this->credentials();
        $soap = F2XadesSigner::sign($this->xml(),$key,$pem);
        $this->expectException(RuntimeException::class);
        F2XadesVerifier::verify(str_replace('text/xml','application/octet-stream',$soap),$pem);
    }

    public function testUntrustedCertificateRejected(): void
    {
        [$key,$pem] = $this->credentials();
        [, $other] = $this->credentials();
        $soap = F2XadesSigner::sign($this->xml(),$key,$pem);
        $this->expectException(RuntimeException::class);
        F2XadesVerifier::verify($soap,$other);
    }
}
