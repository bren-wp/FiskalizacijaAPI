<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\ResponseParser;
use PHPUnit\Framework\TestCase;

final class ResponseSignatureTest extends TestCase
{
    private function fixture(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $pem = openssl_pkey_get_details($key)['key'];
        $dom = new DOMDocument();
        $dom->loadXML('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunOdgovor Id="response"><t:Zaglavlje><t:IdPoruke>c1234567-1234-1234-1234-123456789abc</t:IdPoruke></t:Zaglavlje><t:Jir>12345678-1234-1234-1234-123456789abc</t:Jir></t:RacunOdgovor></s:Body></s:Envelope>');
        $body = $dom->getElementsByTagNameNS('http://www.apis-it.hr/fin/2012/types/f73', 'RacunOdgovor')->item(0);
        $digest = base64_encode(hash('sha256', $body->C14N(true), true));
        $sigDoc = new DOMDocument();
        $sigDoc->loadXML('<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><ds:Reference URI="#response"><ds:Transforms><ds:Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><ds:Transform Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue>'.$digest.'</ds:DigestValue></ds:Reference></ds:SignedInfo><ds:SignatureValue/></ds:Signature>');
        $sig = $body->appendChild($dom->importNode($sigDoc->documentElement, true));
        $info = $sig->firstElementChild;
        self::assertTrue(openssl_sign($info->C14N(true), $signed, $key, OPENSSL_ALGO_SHA256));
        $sig->lastElementChild->textContent = base64_encode($signed);
        $csr = openssl_csr_new(['commonName' => 'CI test only'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_x509_export($certificate, $certPem));
        return [$dom->saveXML(), $pem, $certPem];
    }

    public function testValidSignatureAndCorrelation(): void
    {
        [$xml, $pem] = $this->fixture();
        self::assertSame('12345678-1234-1234-1234-123456789abc', (new ResponseParser($xml))->getVerifiedJir($pem, 'c1234567-1234-1234-1234-123456789abc'));
    }

    public function testTamperedJir(): void
    {
        [$xml, $pem] = $this->fixture();
        $this->expectException(RuntimeException::class);
        (new ResponseParser(str_replace('12345678-', '87654321-', $xml)))->getVerifiedJir($pem, 'c1234567-1234-1234-1234-123456789abc');
    }

    public function testWrongTrustedKey(): void
    {
        [$xml] = $this->fixture();
        [, $pem] = $this->fixture();
        $this->expectException(RuntimeException::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'c1234567-1234-1234-1234-123456789abc');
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
        (new ResponseParser($xml))->getVerifiedJir($pem, 'c1234567-1234-1234-1234-123456789abc');
    }

    public function testUnsignedResponse(): void
    {
        [$xml, $pem] = $this->fixture();
        $xml = preg_replace('~<ds:Signature\b.*?</ds:Signature>~s', '', $xml);
        $this->expectException(RuntimeException::class);
        (new ResponseParser($xml))->getVerifiedJir($pem, 'c1234567-1234-1234-1234-123456789abc');
    }

    private function request(): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="http://www.apis-it.hr/fin/2012/types/f73"><s:Body><t:RacunZahtjev><t:Zaglavlje><t:IdPoruke>c1234567-1234-1234-1234-123456789abc</t:IdPoruke></t:Zaglavlje></t:RacunZahtjev></s:Body></s:Envelope>';
    }

    private function fiscalClient(string $xml): \Brendigo\Fiskalizacija\Fiskalizacija
    {
        return new class($xml) extends \Brendigo\Fiskalizacija\Fiskalizacija {
            public int $calls = 0;
            public function __construct(private string $xml) {}
            protected function createSoapClient(): \Brendigo\Fiskalizacija\SoapClient
            {
                $this->calls++;
                return new class($this->xml) extends \Brendigo\Fiskalizacija\SoapClient {
                    public function __construct(private string $xml) {}
                    public function send($payload)
                    {
                        return new ResponseParser($this->xml);
                    }
                };
            }
        };
    }

    public function testFiscalApiRejectsMissingTrustBeforeNetwork(): void
    {
        [$xml] = $this->fixture();
        $client = $this->fiscalClient($xml);
        try {
            $client->sendSoap($this->request());
            self::fail('Zahtjev bez pouzdanog certifikata mora biti odbijen.');
        } catch (RuntimeException $e) {
            self::assertSame(0, $client->calls);
        }
    }

    public function testFiscalApiAcceptsValidSignatureWithRotatingCertificates(): void
    {
        [$xml, , $cert] = $this->fixture();
        [, , $other] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$other, $cert]);
        self::assertSame('12345678-1234-1234-1234-123456789abc', $client->sendSoap($this->request())->getJir());
        self::assertSame(1, $client->calls);
    }

    public function testFiscalApiRejectsUnsignedResponse(): void
    {
        [$xml, , $cert] = $this->fixture();
        $xml = preg_replace('~<ds:Signature\b.*?</ds:Signature>~s', '', $xml);
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$cert]);
        $this->expectException(RuntimeException::class);
        $client->sendSoap($this->request());
    }

    public function testFiscalApiRejectsUntrustedResponse(): void
    {
        [$xml] = $this->fixture();
        [, , $other] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$other]);
        $this->expectException(RuntimeException::class);
        $client->sendSoap($this->request());
    }

    public function testFiscalApiRejectsWrongRequestId(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$cert]);
        $this->expectException(RuntimeException::class);
        $client->sendSoap(str_replace('c1234567-', 'd1234567-', $this->request()));
    }

    public function testFiscalApiRejectsInvalidRequestBeforeNetwork(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$cert]);
        try {
            $client->sendSoap(str_replace('c1234567-', 'invalid-', $this->request()));
            self::fail('Neispravan UUID mora biti odbijen.');
        } catch (RuntimeException $e) {
            self::assertSame(0, $client->calls);
        }
    }

    public function testAuthenticatedParserCannotBeMutatedThroughDom(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$cert]);
        $parsed = $client->sendSoap($this->request());
        $parsed->document()->getElementsByTagNameNS('*', 'Jir')->item(0)->textContent = '87654321-1234-1234-1234-123456789abc';
        $parsed->body()->getElementsByTagNameNS('*', 'Jir')->item(0)->textContent = '87654321-1234-1234-1234-123456789abc';
        $parsed->query('//tns:Jir')->item(0)->textContent = '87654321-1234-1234-1234-123456789abc';
        self::assertSame('12345678-1234-1234-1234-123456789abc', $parsed->getJir());
    }

    public function testLowLevelParserRequiresOriginalRequest(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = new \Brendigo\Fiskalizacija\SoapClient('https://example.test');
        $client->setResponsePolicy(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$cert]));
        $this->expectException(RuntimeException::class);
        $client->parseResponse($xml, 200);
    }

    public function testLowLevelParserRequiresTrust(): void
    {
        [$xml] = $this->fixture();
        $client = new \Brendigo\Fiskalizacija\SoapClient('https://example.test');
        $this->expectException(RuntimeException::class);
        $client->parseResponse($xml, 200, $this->request());
    }

    public function testLowLevelParserAcceptsAuthenticatedJir(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = new \Brendigo\Fiskalizacija\SoapClient('https://example.test');
        $client->setResponsePolicy(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$cert]));
        self::assertSame('12345678-1234-1234-1234-123456789abc', $client->parseResponse($xml, 200, $this->request())->getJir());
    }

    public function testLegacyParserCannotReturnRawFiscalResponse(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = $this->fiscalClient($xml);
        $client->setTrustedCisCertificates([$cert]);
        $this->expectException(RuntimeException::class);
        $client->parseResponse($xml, 200);
    }

    public function testLowLevelParserRejectsUnsignedResponse(): void
    {
        [$xml, , $cert] = $this->fixture();
        $client = new \Brendigo\Fiskalizacija\SoapClient('https://example.test');
        $client->setResponsePolicy(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$cert]));
        $xml = preg_replace('~<ds:Signature\b.*?</ds:Signature>~s', '', $xml);
        $this->expectException(RuntimeException::class);
        $client->parseResponse($xml, 200, $this->request());
    }
    public function testF1NetworkRejectsMissingRevocationBeforeNetwork(): void
    {
        [, , $pem]=$this->fixture();
        $client=new \Brendigo\Fiskalizacija\SoapClient(\Brendigo\Fiskalizacija\F1Operation::EDUC);
        $client->setResponsePolicy(new \Brendigo\Fiskalizacija\FiscalResponsePolicy([$pem]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('provjere opoziva CIS');
        $client->send($this->request());
    }
}
