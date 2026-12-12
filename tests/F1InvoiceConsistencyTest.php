<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1InvoiceConsistency;
use Brendigo\Fiskalizacija\Fiskalizacija;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunZahtjev;
use Brendigo\Fiskalizacija\Generators\ZaglavljeType;
use Brendigo\Fiskalizacija\Generators\PorezType;
use Brendigo\Fiskalizacija\Generators\NaknadaType;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/Fixtures/OfflineFiscalFixture.php';

final class F1InvoiceConsistencyTest extends TestCase
{
    private function invoice(OpenSSLAsymmetricKey $key,bool $negative=false): string
    {
        $bill=new RacunType();
        OfflineFiscalFixture::fill($bill,$key);
        $sign=$negative?'-':'';
        $bill->setPdv([new PorezType('25',$sign.'100.00',$sign.'25.00'),
            new PorezType('13',$sign.'10.00',$sign.'1.30'),new PorezType('5',$sign.'10.00',$sign.'0.50')]);
        $bill->setIznosOslobPdv($sign.'2.00');
        $bill->setIznosNePodlOpor($sign.'1.00');
        $fee=new NaknadaType();
        $fee->setNazivN('Test');
        $fee->setIznosN($sign.'0.50');
        $bill->setNaknade([$fee]);
        $bill->setIznosUkupno($sign.'150.30');
        $bill->generirajZastKod($key,$bill->getOib(),$bill->getDatVrijeme(),'1','TEST','1',$bill->getIznosUkupno());
        $request=new RacunZahtjev();
        $request->setRacun($bill);
        $request->setZaglavlje(new ZaglavljeType());
        return (new XMLSerializer($request))->toXml();
    }

    private function mutate(string $xml,string $field,string $value): string
    {
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($xml,LIBXML_NONET));
        $nodes=$doc->getElementsByTagNameNS(OfflineFiscalFixture::NS,$field);
        self::assertGreaterThan(0,$nodes->length);
        $nodes->item(0)->textContent=$value;
        return $doc->saveXML();
    }

    public function testValidPositiveAndNegativeOrdinaryInvoices(): void
    {
        [$key]=OfflineFiscalFixture::credentials();
        foreach ([false,true] as $negative) {
            F1InvoiceConsistency::validate($this->invoice($key,$negative),$key);
            $this->addToAssertionCount(1);
        }
    }

    public function testInvalidTotalsTaxAmountsAndZki(): void
    {
        [$key]=OfflineFiscalFixture::credentials();
        $xml=$this->invoice($key);
        foreach ([['IznosUkupno','150.31','Ukupan iznos'],['Iznos','25.01','Iznos PDV-a'],
            ['Stopa','20.00','stopa PDV-a'],['USustPdv','false','izvan sustava'],
            ['ZastKod',str_repeat('a',32),'ZKI ne odgovara'],['NakDost','true','Posebni ili povijesni']] as [$field,$value,$message]) {
            try {
                F1InvoiceConsistency::validate($this->mutate($xml,$field,$value),$key);
                self::fail('Neispravan račun mora biti odbijen.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString($message,$e->getMessage());
            }
        }
    }

    public function testPublicStrictSubmitRejectsBeforeNetwork(): void
    {
        [$key,$pem]=OfflineFiscalFixture::credentials();
        $path=tempnam(sys_get_temp_dir(),'brendigo-f1-check-');
        self::assertNotFalse($path);
        try {
            self::assertTrue(openssl_pkcs12_export_to_file($pem,$path,$key,'offline-only'));
            $api=new Fiskalizacija($path,'offline-only','TLS',true);
            $xml=$this->invoice($key);
            $api->validateNewInvoiceXml($xml);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Ukupan iznos');
            $api->submitNewInvoiceXml($this->mutate($xml,'IznosUkupno','150.31'));
        } finally {
            unlink($path);
        }
    }
}
