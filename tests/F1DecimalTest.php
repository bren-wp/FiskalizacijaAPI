<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1Decimal;
use Brendigo\Fiskalizacija\F1Zki;
use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1RequestSigner;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunNapojnicaType;
use Brendigo\Fiskalizacija\Generators\RacunPNPType;
use Brendigo\Fiskalizacija\Generators\RacunPDType;
use Brendigo\Fiskalizacija\Generators\PorezType;
use Brendigo\Fiskalizacija\Generators\PorezOstaloType;
use Brendigo\Fiskalizacija\Generators\NaknadaType;
use Brendigo\Fiskalizacija\Generators\NapojnicaType;
use Brendigo\Fiskalizacija\Generators\RacunZahtjev;
use Brendigo\Fiskalizacija\Generators\ZaglavljeType;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/Fixtures/OfflineFiscalFixture.php';

final class F1DecimalTest extends TestCase
{
    public function testExactSchemaLimitsAndNormalization(): void
    {
        foreach ([['999999999999999.99','999999999999999.99'],['-999999999999999.99','-999999999999999.99'],
            ['+001.2','1.20'],['-0.00','0.00'],['-0.01','-0.01'],[0,'0.00'],[-125,'-125.00']] as [$input,$expected]) {
            self::assertSame($expected,F1Decimal::amount($input));
        }
        self::assertSame('999.99',F1Decimal::rate('999.99'));
    }

    public function testRejectsFloatAndInvalidTextWithoutRounding(): void
    {
        foreach ([1.25,INF,NAN,true,null,[], '1e2','1,25','1.234','1.',' 1.00','1000000000000000.00', "1.00\n"] as $value) {
            try {
                F1Decimal::amount($value);
                self::fail('Neispravan decimalni iznos mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        F1Decimal::rate('1000.00');
    }

    public function testAllEightModelsPreserveCentsAndRejectInvalidUpdates(): void
    {
        $max='999999999999999.99';
        foreach ([new RacunType(),new RacunNapojnicaType(),new RacunPNPType(),new RacunPDType()] as $bill) {
            $bill->setIznosUkupno($max);
            self::assertSame($max,$bill->getIznosUkupno());
            $bill->setIznosOslobPdv('-1.2');
            self::assertSame('-1.20',$bill->getIznosOslobPdv());
            $bill->setIznosOslobPdv(null);
            self::assertNull($bill->getIznosOslobPdv());
            $bill->setIznosMarza($max);
            self::assertSame($max,$bill->getIznosMarza());
            $bill->setIznosNePodlOpor($max);
            self::assertSame($max,$bill->getIznosNePodlOpor());
            try {
                $bill->setIznosUkupno(1.25);
                self::fail('Float mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertSame($max,$bill->getIznosUkupno());
            }
        }
        foreach ([new PorezType('25',$max,'1.2'),new PorezOstaloType('Test','25',$max,'1.2')] as $tax) {
            self::assertSame('25.00',$tax->getStopa());
            self::assertSame($max,$tax->getOsnovica());
            self::assertSame('1.20',$tax->getIznos());
            $tax->setIznos($max);
            self::assertSame($max,$tax->getIznos());
            try {
                $tax->setStopa('1000.00');
                self::fail('Stopa izvan XSD raspona mora biti odbijena.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('25.00',$tax->getStopa());
            }
        }
        $fee=new NaknadaType();
        $fee->setIznosN($max);
        self::assertSame($max,$fee->getIznosN());
        $tip=new NapojnicaType($max,'T');
        self::assertSame($max,$tip->getIznosNapojnice());
        $tip->setIznosNapojnice('2.5');
        self::assertSame('2.50',$tip->getIznosNapojnice());
    }

    public function testLargeInvoiceAmountMatchesXmlAndZkiBytes(): void
    {
        [$key,$pem]=OfflineFiscalFixture::credentials();
        $bill=new RacunType();
        OfflineFiscalFixture::fill($bill,$key);
        // Synthetic lexical boundary test, not a tax arithmetic or CIS acceptance test.
        $amount='999999999999999.99';
        $bill->setIznosUkupno($amount);
        $zki=$bill->generirajZastKod($key,$bill->getOib(),$bill->getDatVrijeme(),'1','TEST','1',$bill->getIznosUkupno());
        self::assertTrue(openssl_sign('11111111119'.'09.12.2026 12:00:00'.'1'.'TEST'.'1'.$amount,$sig,$key,OPENSSL_ALGO_SHA256));
        self::assertSame(md5($sig),$zki);
        $request=new RacunZahtjev();
        $request->setRacun($bill);
        $request->setZaglavlje(new ZaglavljeType());
        $soap=F1RequestSigner::sign((new XMLSerializer($request))->toXml(),$key,$pem);
        F1ContractValidator::validateSoap($soap);
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($soap,LIBXML_NONET));
        self::assertSame($amount,$doc->getElementsByTagNameNS(OfflineFiscalFixture::NS,'IznosUkupno')->item(0)->textContent);
        self::assertSame($zki,$doc->getElementsByTagNameNS(OfflineFiscalFixture::NS,'ZastKod')->item(0)->textContent);
    }
}
