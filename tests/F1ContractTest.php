<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use PHPUnit\Framework\TestCase;

final class F1ContractTest extends TestCase
{
    private function envelope(string $message): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'.$message.'</s:Body></s:Envelope>';
    }

    public function testOfficialEchoSchema(): void
    {
        F1ContractValidator::validateSoap($this->envelope('<EchoRequest xmlns="http://www.apis-it.hr/fin/2012/types/f73">test</EchoRequest>'));
        self::assertTrue(true);
    }

    public function testRejectsIncompleteInvoice(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F1 poruka nije usklađena');
        F1ContractValidator::validateSoap($this->envelope('<RacunZahtjev xmlns="http://www.apis-it.hr/fin/2012/types/f73"/>'));
    }

    public function testRejectsWrongNamespace(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F1 poruka nije usklađena');
        F1ContractValidator::validateSoap($this->envelope('<EchoRequest xmlns="urn:wrong">test</EchoRequest>'));
    }
    public function testEchoRequiresTlsPolicyBeforeNetwork(): void
    {
        $client=new \Brendigo\Fiskalizacija\SoapClient(\Brendigo\Fiskalizacija\F1Operation::EDUC);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TLS politika opoziva');
        $client->send($this->envelope('<EchoRequest xmlns="http://www.apis-it.hr/fin/2012/types/f73">test</EchoRequest>'));
    }
}
