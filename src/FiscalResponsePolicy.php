<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Pouzdani aplikacijski certifikati CIS-a; odvojeni od TLS i klijentskog certifikata.
 * Certifikate mora neovisno pribaviti i konfigurirati operator za odgovarajuće okruženje.
 */
final class FiscalResponsePolicy
{
    private const NS = 'http://www.apis-it.hr/fin/2012/types/f73';
    private array $certificates;

    public function __construct(array $certificates, private ?CertificateRevocationPolicy $revocation = null, private ?LivePkiPolicy $livePki = null)
    {
        if (count($certificates) < 1 || count($certificates) > 4) {
            throw new RuntimeException('Konfigurirajte od jednog do četiri pouzdana CIS certifikata.');
        }
        foreach ($certificates as $pem) {
            if (!is_string($pem) || !str_contains($pem, '-----BEGIN CERTIFICATE-----')
                || !($cert = openssl_x509_read($pem))) {
                throw new RuntimeException('Neispravan CIS aplikacijski certifikat.');
            }
            $key = openssl_pkey_get_public($cert);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
                throw new RuntimeException('CIS certifikat mora sadržavati valjani RSA ključ.');
            }
        }
        $this->certificates = array_values($certificates);
    }

    /** Izvodi očekivanja iz stvarno poslanog SOAP zahtjeva, prije mrežnog poziva. */
    public static function requestContext(string $payload): array
    {
        if ($payload === '' || strlen($payload) > 4 * 1024 * 1024) {
            throw new RuntimeException('Neispravna veličina SOAP zahtjeva.');
        }
        $doc = new DOMDocument();
        if (!$doc->loadXML($payload, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) {
            throw new RuntimeException('Neispravan SOAP zahtjev.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        $xp->registerNamespace('f', self::NS);
        $nodes = $xp->query('/s:Envelope/s:Body/*');
        if ($xp->query('/s:Envelope/s:Body')->length !== 1 || $nodes->length !== 1) {
            throw new RuntimeException('Nejednoznačan SOAP zahtjev.');
        }
        $node = $nodes->item(0);
        if ($node->namespaceURI !== self::NS) {
            throw new RuntimeException('Nepoznati fiskalizacijski protokol.');
        }
        $operation = F1Operation::forRequest($node->localName);
        if ($node->localName === 'EchoRequest') {
            if ($node->childElementCount !== 0) {
                throw new RuntimeException('Neispravan Echo zahtjev.');
            }
            return $operation + ['echo' => $node->textContent];
        }
        $ids = $xp->query('./f:Zaglavlje/f:IdPoruke', $node);
        if ($ids->length !== 1 || $ids->item(0)->childElementCount !== 0
            || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $ids->item(0)->textContent)) {
            throw new RuntimeException('Zahtjev mora sadržavati jednoznačan UUID poruke.');
        }
        return $operation + ['id' => $ids->item(0)->textContent];
    }

    public function activeCertificates(): array
    {
        $now = time();
        $active = array_filter($this->certificates, static function (string $pem) use ($now): bool {
            $info = openssl_x509_parse($pem);
            return $info !== false && ($info['validFrom_time_t'] ?? PHP_INT_MAX) <= $now
                && ($info['validTo_time_t'] ?? 0) > $now;
        });
        if (!$active) {
            throw new RuntimeException('Nema trenutno valjanog pouzdanog CIS aplikacijskog certifikata.');
        }
        if ($this->revocation !== null || $this->livePki !== null) {
            $active = array_filter($active, function (string $pem): bool {
                try {
                    $this->revocation?->assertValid($pem);
                    $this->livePki?->assertValid($pem);
                    return true;
                } catch (RuntimeException $e) {
                    return false;
                }
            });
            if (!$active) {
                throw new RuntimeException('Nijedan CIS certifikat nije prošao provjeru opoziva.');
            }
        }
        return $active;
    }

    public function requireRevocation(): void
    {
        if ($this->revocation === null && $this->livePki === null) {
            throw new RuntimeException('Za F2 mrežno slanje obvezna je politika provjere opoziva CIS certifikata.');
        }
    }

    public function requireLiveRevocation(): void
    {
        $this->requireRevocation();
        if ($this->livePki === null) {
            throw new RuntimeException('Za mrežno slanje obvezna je aktualna OCSP/CRL politika CIS certifikata.');
        }
    }

    public function authenticate(ResponseParser $response, array $context): void
    {
        $body = $response->body();
        if ($body->namespaceURI !== self::NS || $body->localName !== $context['response']) {
            throw new RuntimeException('Neočekivana vrsta fiskalnog odgovora.');
        }
        $verified = false;
        foreach ($this->activeCertificates() as $pem) {
            try {
                ResponseSignatureVerifier::verify($body, $pem);
                $verified = true;
                break;
            } catch (RuntimeException $e) {
                // Pokušaj drugi neovisno konfigurirani certifikat tijekom rotacije.
            }
        }
        if (!$verified) {
            throw new RuntimeException('Autentifikacija fiskalnog odgovora nije uspjela.');
        }
        $ids = $response->query('/soap:Envelope/soap:Body/*/tns:Zaglavlje/tns:IdPoruke');
        if ($ids->length !== 1 || $ids->item(0)->childElementCount !== 0
            || !hash_equals($context['id'], $ids->item(0)->textContent)) {
            throw new RuntimeException('Fiskalni odgovor nije povezan s poslanim zahtjevom.');
        }
    }

    public static function authenticateEcho(ResponseParser $response, string $expected): void
    {
        $body = $response->body();
        if ($body->namespaceURI !== self::NS || $body->localName !== 'EchoResponse'
            || $body->childElementCount !== 0 || !hash_equals($expected, $body->textContent)) {
            throw new RuntimeException('Echo odgovor ne odgovara zahtjevu.');
        }
    }
}
