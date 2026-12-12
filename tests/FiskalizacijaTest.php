<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\Fiskalizacija;
use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunZahtjev;
use Brendigo\Fiskalizacija\Generators\ZaglavljeType;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/Fixtures/OfflineFiscalFixture.php';

final class FiskalizacijaTest extends TestCase
{
    public function testPublicInvoiceApiAndAuthenticatedSyntheticJir(): void
    {
        [$key,$pem]=OfflineFiscalFixture::credentials();
        $path=tempnam(sys_get_temp_dir(),'brendigo-f1-');
        self::assertNotFalse($path);
        try {
            self::assertTrue(openssl_pkcs12_export_to_file($pem,$path,$key,'offline-only'));
            $api=new Fiskalizacija($path,'offline-only','TLS',true);
            self::assertNotEmpty($api->getPrivateKey());
            self::assertSame('Brendigo offline test',$api->certificateInfo()['subject']['CN']);
            $bill=new RacunType();
            OfflineFiscalFixture::fill($bill,$key);
            $bill->setOibPrimateljaRacuna('11111111119');
            $header=new ZaglavljeType();
            $request=new RacunZahtjev();
            $request->setRacun($bill);
            $request->setZaglavlje($header);
            $xml=(new XMLSerializer($request))->toXml();
            F1ContractValidator::validateSoap($api->plainXML($xml));
            $soap=$api->signXML($xml);
            F1ContractValidator::validateSoap($soap);
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$bill->getZastKod());
            try {
                $api->signAndSend($request);
                self::fail('Mrežno slanje bez CIS povjerenja mora biti odbijeno.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Nedostaju pouzdani CIS',$e->getMessage());
            }
            $api->setTrustedCisCertificates([$pem]);
            $response=OfflineFiscalFixture::response('RacunOdgovor',$header->getIdPoruke(),$key);
            F1ContractValidator::validateSoap($response);
            self::assertSame(OfflineFiscalFixture::JIR,$api->parseResponse($response,200,$soap)->getJir());
            try {
                $api->setCertificate($path,'wrong-password');
                self::fail('Pogrešna lozinka mora biti odbijena.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('PKCS#12',$e->getMessage());
            }
            self::assertSame('Brendigo offline test',$api->certificateInfo()['subject']['CN']);
            F1ContractValidator::validateSoap($api->signXML($xml));
        } finally {
            unlink($path);
        }
    }
}
