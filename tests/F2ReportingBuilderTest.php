<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2ReportingBuilder;
use Brendigo\Fiskalizacija\F2SoapClient;
use Brendigo\Fiskalizacija\F2XadesVerifier;
use PHPUnit\Framework\TestCase;

final class F2ReportingBuilderTest extends TestCase
{
    private function credentials(): array
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        return [$key,$pem];
    }

    private function base(): array
    {
        return ['brojDokumenta'=>'TEST-1','datumIzdavanja'=>'2026-12-01','oibPorezniBrojIzdavatelja'=>'11111111119','oibPorezniBrojPrimatelja'=>'11111111119'];
    }

    public function testPaymentAndRejectionAndAuthorizationAreSigned(): void
    {
        [$key,$pem]=$this->credentials();
        $payment=$this->base()+['datumNaplate'=>'2026-12-09','naplaceniIznos'=>'12.34','nacinPlacanja'=>'T'];
        $rejection=$this->base()+['datumOdbijanja'=>'2026-12-09','vrstaRazlogaOdbijanja'=>'O','razlogOdbijanja'=>'Test & razlog'];
        $documents=[
            'EvidentirajNaplatuOdgovor'=>F2ReportingBuilder::payments([$payment],'payment-1',$key,$pem),
            'EvidentirajOdbijanjeOdgovor'=>F2ReportingBuilder::rejections([$rejection],'rejection-1',$key,$pem),
            'OvlastenjaFiskalizacijeOdgovor'=>F2ReportingBuilder::authorizations('11111111119','auth-1',$key,$pem),
        ];
        foreach ($documents as $response=>$soap) {
            F2XadesVerifier::verify($soap,$pem);
            self::assertSame($response,F2SoapClient::requestContext($soap)['response']);
        }
    }

    public function testInvalidOibRejected(): void
    {
        [$key,$pem]=$this->credentials();
        $this->expectException(InvalidArgumentException::class);
        F2ReportingBuilder::authorizations('11111111111','auth-1',$key,$pem);
    }

    public function testInvalidBatchRejected(): void
    {
        [$key,$pem]=$this->credentials();
        $this->expectException(InvalidArgumentException::class);
        F2ReportingBuilder::payments([],'payment-1',$key,$pem);
    }
}
