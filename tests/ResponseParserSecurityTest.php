<?php

use Nticaric\Fiskalizacija\ResponseParser;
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

    public function testParsesUuid(): void
    {
        $id = '12345678-1234-1234-1234-123456789abc';
        $parser = new ResponseParser('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor><t:Jir>'.$id.'</t:Jir></t:RacunOdgovor></s:Body></s:Envelope>');
        self::assertSame($id, $parser->getJir());
    }
}
