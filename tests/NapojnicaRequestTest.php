<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1Operation;
use Brendigo\Fiskalizacija\F1RequestSigner;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use Brendigo\Fiskalizacija\Generators\NapojnicaType;
use Brendigo\Fiskalizacija\Generators\NapojnicaZahtjev;
use Brendigo\Fiskalizacija\Generators\RacunNapojnicaType;
use Brendigo\Fiskalizacija\Generators\ZaglavljeType;
use Brendigo\Fiskalizacija\SoapClient;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/Fixtures/OfflineFiscalFixture.php';

final class NapojnicaRequestTest extends TestCase
{
    public function testSignedTipAndCorrelatedSyntheticResponse(): void
    {
        [$key,$pem]=OfflineFiscalFixture::credentials();
        $bill=new RacunNapojnicaType();
        OfflineFiscalFixture::fill($bill,$key);
        $bill->setOibPrimateljaRacuna('11111111119');
        $bill->setNapojnica(new NapojnicaType('2.00','T'));
        $request=new NapojnicaZahtjev();
        $header=new ZaglavljeType();
        $request->setZaglavlje($header);
        $request->setRacun($bill);
        $soap=F1RequestSigner::sign((new XMLSerializer($request))->toXml(),$key,$pem);
        F1ContractValidator::validateSoap($soap);
        $response=OfflineFiscalFixture::response('NapojnicaOdgovor',$header->getIdPoruke(),$key);
        F1ContractValidator::validateSoap($response);
        $client=new SoapClient(F1Operation::EDUC);
        $client->setResponsePolicy(new FiscalResponsePolicy([$pem]));
        $result=$client->parseResponse($response,200,$soap);
        self::assertSame('p002',$result->query('//tns:PorukaOdgovora/tns:SifraPoruke')->item(0)->textContent);
        self::assertSame('Uspješna dostava podataka o napojnici.',$result->query('//tns:PorukaOdgovora/tns:Poruka')->item(0)->textContent);
        $wrong=OfflineFiscalFixture::response('NapojnicaOdgovor','12345678-1234-1234-1234-123456789abc',$key);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nije povezan');
        $client->parseResponse($wrong,200,$soap);
    }
}
