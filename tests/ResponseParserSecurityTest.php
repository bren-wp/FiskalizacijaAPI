<?php

use Brendigo\Fiskalizacija\ResponseParser;
use PHPUnit\Framework\TestCase;

final class ResponseParserSecurityTest extends TestCase
{
    public function testRejectsDoctype(): void
    {
        $this->expectException(\Exception::class);
        new ResponseParser('<!DOCTYPE root [<!ENTITY x "test">]><root>&x;</root>');
    }

    public function testRejectsInvalidJir(): void
    {
        $parser = new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor><t:Jir>invalid</t:Jir></t:RacunOdgovor></s:Body></s:Envelope>');
        $this->expectException(\Exception::class);
        $parser->getJir();
    }

    public function testRejectsUnauthenticatedUuid(): void
    {
        $id = '12345678-1234-1234-1234-123456789abc';
        $parser = new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor><t:Jir>'.$id.'</t:Jir></t:RacunOdgovor></s:Body></s:Envelope>');
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('JIR nije autentificiran.');
        $parser->getJir();
    }

    public function testRejectsAmbiguousSoapBody(): void
    {
        $this->expectException(\Exception::class);
        new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><one/><two/></s:Body></s:Envelope>');
    }

    public function testRejectsSoapFault(): void
    {
        $this->expectException(\Exception::class);
        new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault/></s:Body></s:Envelope>');
    }

    public function testRejectsJirWithErrors(): void
    {
        $parser = new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor><t:Jir>12345678-1234-1234-1234-123456789abc</t:Jir><t:Greske><t:Greska/></t:Greske></t:RacunOdgovor></s:Body></s:Envelope>');
        $this->expectException(\Exception::class);
        $parser->getJir();
    }

    public function testRejectsOversizedResponse(): void
    {
        $this->expectException(\Exception::class);
        new ResponseParser(str_repeat('x', 4 * 1024 * 1024 + 1));
    }

    public function testRejectsInsecureTransport(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \Brendigo\Fiskalizacija\SoapClient('http://example.test');
    }

    public function testRejectsCredentialsInEndpoint(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \Brendigo\Fiskalizacija\SoapClient('https://user:password@example.test');
    }
}
