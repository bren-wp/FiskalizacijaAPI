<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1RequestSigner;
use Brendigo\Fiskalizacija\Fiskalizacija;
use Brendigo\Fiskalizacija\ResponseSignatureVerifier;
use PHPUnit\Framework\TestCase;

final class F1RequestSignerTest extends TestCase
{
    private function certificate(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'Brendigo test only'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertNotFalse($cert);
        self::assertTrue(openssl_x509_export($cert, $pem));
        return [$key, $pem];
    }

    private function xml(): string
    {
        return '<f:DohvatiRadnoVrijemeZahtjev xmlns:f="http://www.apis-it.hr/fin/2012/types/f73" Id="request"><f:Zaglavlje><f:IdPoruke>12345678-1234-1234-1234-123456789abc</f:IdPoruke><f:DatumVrijeme>09.12.2026T12:00:00</f:DatumVrijeme></f:Zaglavlje><f:Oib>00000000000</f:Oib><f:OznPosPr>TEST</f:OznPosPr><f:VrstaRadnogVremena>SVE</f:VrstaRadnogVremena><f:OibOper>00000000000</f:OibOper></f:DohvatiRadnoVrijemeZahtjev>';
    }

    private function body(string $soap): DOMElement
    {
        $doc = new DOMDocument();
        self::assertTrue($doc->loadXML($soap, LIBXML_NONET));
        return $doc->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0)->firstElementChild;
    }

    public function testSignedWorkingHoursRequestMatchesOfficialSchemaAndSignature(): void
    {
        [$key, $cert] = $this->certificate();
        $soap = F1RequestSigner::sign($this->xml(), $key, $cert);
        F1ContractValidator::validateSoap($soap);
        $root = $this->body($soap);
        self::assertSame('DohvatiRadnoVrijemeZahtjev', $root->localName);
        self::assertSame(1, $root->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'Signature')->length);
        ResponseSignatureVerifier::verify($root, $cert);
    }

    public function testRejectTamperedSignedRequest(): void
    {
        [$key, $cert] = $this->certificate();
        $soap = F1RequestSigner::sign($this->xml(), $key, $cert);
        $this->expectException(RuntimeException::class);
        ResponseSignatureVerifier::verify($this->body(str_replace('>SVE<', '>IZNIMKE<', $soap)), $cert);
    }

    public function testRejectExistingSignature(): void
    {
        [$key, $cert] = $this->certificate();
        $xml = str_replace('</f:DohvatiRadnoVrijemeZahtjev>', '<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></f:DohvatiRadnoVrijemeZahtjev>', $this->xml());
        $this->expectException(RuntimeException::class);
        F1RequestSigner::sign($xml, $key, $cert);
    }

    public function testRejectDuplicateReferenceId(): void
    {
        [$key, $cert] = $this->certificate();
        $this->expectException(RuntimeException::class);
        F1RequestSigner::sign(str_replace('<f:Zaglavlje>', '<f:Zaglavlje Id="request">', $this->xml()), $key, $cert);
    }

    public function testRejectMismatchedCertificate(): void
    {
        [$key] = $this->certificate();
        [, $otherCert] = $this->certificate();
        $this->expectException(RuntimeException::class);
        F1RequestSigner::sign($this->xml(), $key, $otherCert);
    }

    public function testPkcs12ApiAndFailedReplacement(): void
    {
        [$key, $cert] = $this->certificate();
        $path = tempnam(sys_get_temp_dir(), 'brendigo-p12-');
        try {
            self::assertTrue(openssl_pkcs12_export_to_file($cert, $path, $key, 'test-only'));
            $api = new Fiskalizacija($path, 'test-only', 'TLS', true);
            F1ContractValidator::validateSoap($api->signXML($this->xml()));
            try {
                $api->setCertificate('https://example.test/invalid.p12', 'test-only');
                self::fail('Udaljeni certifikat mora biti odbijen.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('lokalna datoteka', $e->getMessage());
            }
            ResponseSignatureVerifier::verify($this->body($api->signXML($this->xml())), $cert);
        } finally {
            unlink($path);
        }
    }

    public function testRejectDoctypeBeforeSigning(): void
    {
        [$key, $cert] = $this->certificate();
        $this->expectException(InvalidArgumentException::class);
        F1RequestSigner::sign('<!DOCTYPE root [<!ENTITY x "test">]><root>&x;</root>', $key, $cert);
    }
}
