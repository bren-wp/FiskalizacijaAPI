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

    public function testInvalidReportingFieldsRejectedBeforeSigning(): void
    {
        [$key,$pem]=$this->credentials();
        $payment=$this->base()+['datumNaplate'=>'2026-12-09','naplaceniIznos'=>'12.34','nacinPlacanja'=>'T'];
        $rejection=$this->base()+['datumOdbijanja'=>'2026-12-09','vrstaRazlogaOdbijanja'=>'O','razlogOdbijanja'=>'Razlog'];
        $cases=[
            ['payments',$payment,'datumIzdavanja','2025-12-31'],
            ['payments',$payment,'datumIzdavanja','2026-02-29'],
            ['payments',$payment,'datumNaplate','2100-01-02'],
            ['payments',$payment,'datumNaplate','2026-12-09Z'],
            ['payments',$payment,'nacinPlacanja','X'],
            ['payments',$payment,'naplaceniIznos','1.234'],
            ['payments',$payment,'brojDokumenta',str_repeat('č',101)],
            ['payments',$payment,'brojDokumenta',"A\0B"],
            ['payments',$payment,'brojDokumenta',"\xFF"],
            ['rejections',$rejection,'datumOdbijanja','2026-04-31'],
            ['rejections',$rejection,'vrstaRazlogaOdbijanja','X'],
            ['rejections',$rejection,'razlogOdbijanja',str_repeat('ž',1025)],
            ['rejections',$rejection,'razlogOdbijanja',"A\x01B"],
        ];
        foreach ($cases as [$method,$record,$field,$value]) {
            $invalid=array_replace($record,[$field=>$value]);
            try {
                F2ReportingBuilder::$method([$record,$invalid],'invalid-1',$key,$pem);
                self::fail('Neispravno polje mora biti odbijeno: '.$field);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testOfficialCodeListsAndUnicodeLimitsAreAccepted(): void
    {
        [$key,$pem]=$this->credentials();
        $base=array_replace($this->base(),['brojDokumenta'=>str_repeat('č',100),'datumIzdavanja'=>'2028-02-29']);
        $payments=[];
        foreach (['T','O','Z'] as $code) {
            $payments[]=$base+['datumNaplate'=>'2100-01-01','naplaceniIznos'=>'12.34','nacinPlacanja'=>$code];
        }
        $rejections=[];
        foreach (['N','U','O'] as $code) {
            $rejections[]=$base+['datumOdbijanja'=>'2100-01-01','vrstaRazlogaOdbijanja'=>$code,'razlogOdbijanja'=>str_repeat('ž',1024)];
        }
        F2XadesVerifier::verify(F2ReportingBuilder::payments($payments,'payment-boundary',$key,$pem),$pem);
        F2XadesVerifier::verify(F2ReportingBuilder::rejections($rejections,'rejection-boundary',$key,$pem),$pem);
        self::assertSame('EvidentirajNaplatuOdgovor',F2SoapClient::requestContext(F2ReportingBuilder::payments($payments,'payment-context',$key,$pem))['response']);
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
