<?php
declare(strict_types=1);

use Nticaric\Fiskalizacija\ResponseParser;
use PHPUnit\Framework\TestCase;

final class ResponseSignatureTest extends TestCase
{
    private function fixture(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $pem = openssl_pkey_get_details($key)['key'];
        $dom = new DOMDocument();
        $dom->loadXML('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor Id="response"><t:Zaglavlje><t:IdPoruke>request-1</t:IdPoruke></t:Zaglavlje><t:Jir>12345678-1234-1234-1234-123456789abc</t:Jir></t:RacunOdgovor></s:Body></s:Envelope>');
        $body = $dom->getElementsByTagNameNS('http://www.apis-it.hr/fin/2012/types/f73', 'RacunOdgovor')->item(0);
        $digest = base64_encode(hash('sha256', $body->C14N(true), true));
        $sigDoc = new DOMDocument();
        $sigDoc->loadXML('<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><ds:Reference URI="#response"><ds:Transforms><ds:Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><ds:Transform Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue>'.$digest.'</ds:DigestValue></ds:Reference></ds:SignedInfo><ds:SignatureValue/></ds:Signature>');
        $sig = $body->appendChild($dom->importNode($sigDoc->documentElement, true));
        $info = $sig->firstElementChild;
        self::assertTrue(openssl_sign($info->C14N(true), $signed, $key, OPENSSL_ALGO_SHA256));
        $sig->lastElementChild->textContent = base64_encode($signed);
        return [$dom->saveXML(), $pem];
    }

    public function testValidSignatureAndCorrelation(): void
    {
        [$xml, $pem] = $this->fixture();
        self::assertSame('12345678-1234-1234-1234-123456789abc', (new ResponseParser($xml))->getVerifiedJir($pem, 'request-1'));
    }

    public function testTamperedJir(): void
    {
        [$xml, $pem] = $this->fixture();
        $this->expectException(RuntimeException::class);
        (new ResponseParser(str_replace('12345678-', '87654321-', $xml)))->getVerifiedJir($pem, 'request-1');
    }

    public function testWrongTrustedKey(): void
    {
        [$xml] = $this->fixture();
        [, $pem] = $this->fixture();
        $this->expectException(RuntimeException::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'request-1');
    }

    public function testWrongCorrelation(): void
    {
        [$xml, $pem] = $this->fixture();
        $this->expectException(Exception::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'request-2');
    }

    public function testDuplicateId(): void
    {
        [$xml, $pem] = $this->fixture();
        $xml = str_replace('<s:Body>', '<s:Header><extra Id="response"/></s:Header><s:Body>', $xml);
        $this->expectException(RuntimeException::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'request-1');
    }

    public function testUnsignedResponse(): void
    {
        [$xml, $pem] = $this->fixture();
        $xml = preg_replace('~<ds:Signature\b.*?</ds:Signature>~s', '', $xml);
        $this->expectException(RuntimeException::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'request-1');
    }
}
