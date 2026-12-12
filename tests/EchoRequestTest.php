<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1Operation;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use Brendigo\Fiskalizacija\Generators\EchoRequest;
use Brendigo\Fiskalizacija\SoapClient;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

final class EchoRequestTest extends TestCase
{
    public function testEchoSerializationAndCorrelatedResponse(): void
    {
        $message='Izvanmrežna provjera & hrvatski znakovi čćžšđ';
        $client=new SoapClient(F1Operation::EDUC);
        $soap=$client->addEnvelope((new XMLSerializer(new EchoRequest($message)))->toXml());
        F1ContractValidator::validateSoap($soap);
        self::assertSame($message,FiscalResponsePolicy::requestContext($soap)['echo']);
        $response=$client->addEnvelope('<EchoResponse xmlns="http://www.apis-it.hr/fin/2012/types/f73">'.htmlspecialchars($message,ENT_XML1|ENT_QUOTES,'UTF-8').'</EchoResponse>');
        F1ContractValidator::validateSoap($response);
        self::assertSame($message,$client->parseResponse($response,200,$soap)->body()->textContent);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Echo odgovor ne odgovara');
        $client->parseResponse(str_replace('provjera','izmjena',$response),200,$soap);
    }

    public function testEchoNetworkRequiresTlsPolicy(): void
    {
        $client=new SoapClient(F1Operation::EDUC);
        $soap=$client->addEnvelope((new XMLSerializer(new EchoRequest('offline')))->toXml());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TLS politika opoziva');
        $client->send($soap);
    }
}
