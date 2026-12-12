<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2ReportingBuilder;
use Brendigo\Fiskalizacija\F2SoapClient;
use Brendigo\Fiskalizacija\F2XadesSigner;
use Brendigo\Fiskalizacija\F2XadesVerifier;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/Fixtures/OfflineFiscalFixture.php';

final class Fiskalizacija20Test extends TestCase
{
    public function testF2PaymentApiAndAuthenticatedSyntheticResponse(): void
    {
        [$key,$pem]=OfflineFiscalFixture::credentials();
        $record=['brojDokumenta'=>'TEST-2026','datumIzdavanja'=>'2026-12-01',
            'oibPorezniBrojIzdavatelja'=>'11111111119','oibPorezniBrojPrimatelja'=>'11111111119',
            'datumNaplate'=>'2026-12-09','naplaceniIznos'=>'125.00','nacinPlacanja'=>'T'];
        $soap=F2ReportingBuilder::payments([$record],'offline-payment',$key,$pem);
        F2XadesVerifier::verify($soap,$pem);
        $context=F2SoapClient::requestContext($soap);
        self::assertSame('EvidentirajNaplatuOdgovor',$context['response']);
        $client=new F2SoapClient(new FiscalResponsePolicy([$pem]));
        $ns=$context['namespace'];
        $xml='<f:EvidentirajNaplatuOdgovor xmlns:f="'.$ns.'" f:id="offline-response"><f:datumVrijemeSlanja>2026-12-09T12:00:00.0000</f:datumVrijemeSlanja><f:Odgovor><f:idZahtjeva>123e4567-e89b-12d3-a456-426614174000</f:idZahtjeva><f:prihvacenZahtjev>true</f:prihvacenZahtjev></f:Odgovor></f:EvidentirajNaplatuOdgovor>';
        $response=F2XadesSigner::sign($xml,$key,$pem);
        $result=$client->authenticateResponse($response,$context);
        self::assertTrue($result['accepted']);
        self::assertSame('offline-payment',$result['localId']);
        self::assertSame('123e4567-e89b-12d3-a456-426614174000',$result['serverRequestId']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('trajni F2 dnevnik');
        $client->sendPrepared($soap,$pem);
    }
}
