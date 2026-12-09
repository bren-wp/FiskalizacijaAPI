<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Explicit F1.0 operation mapping from the supplied v1.10 WSDLs. */
final class F1Operation
{
    public const EDUC = 'https://cistest.apis-it.hr:8449/FiskalizacijaServiceTest';
    public const PROD = 'https://cis.porezna-uprava.hr:8449/FiskalizacijaService';
    private const ACTION_BASE = 'http://e-porezna.porezna-uprava.hr/fiskalizacija/2012/services/FiskalizacijaService/';
    private const OPERATIONS = [
        'RacunZahtjev' => ['racuni', 'RacunOdgovor', 'racuni'],
        'ProvjeraZahtjev' => ['provjera', 'ProvjeraOdgovor', 'provjera'],
        'PromijeniNacPlacZahtjev' => ['promijeniNacPlac', 'PromijeniNacPlacOdgovor', 'promijeniNacPlac'],
        'NapojnicaZahtjev' => ['napojnica', 'NapojnicaOdgovor', 'napojnica'],
        'PromijeniPodatkeRacunaZahtjev' => ['promijeniPodatkeRacuna', 'PromijeniPodatkeRacunaOdgovor', 'promijeniPodatkeRacuna'],
        // Both supplied WSDLs publish this same action for two operations.
        'PrijaviRadnoVrijemeZahtjev' => ['prijaviRadnoVrijeme', 'PrijaviRadnoVrijemeOdgovor', 'promijeniPodatkeRacuna'],
        'ObrisiRadnoVrijemeZahtjev' => ['obrisiRadnoVrijeme', 'ObrisiRadnoVrijemeOdgovor', 'obrisiRadnoVrijeme'],
        'DohvatiRadnoVrijemeZahtjev' => ['dohvatiRadnoVrijeme', 'DohvatiRadnoVrijemeOdgovor', 'dohvatiRadnoVrijeme'],
        'PrijaviRadnoVrijemeZaPoslovniceZahtjev' => ['prijaviRadnoVrijemeZaPoslovnice', 'PrijaviRadnoVrijemeZaPoslovniceOdgovor', 'prijaviRadnoVrijemeZaPoslovnice'],
        'EchoRequest' => ['echo', 'EchoResponse', 'echo'],
    ];

    public static function forRequest(string $name): array
    {
        if (!isset(self::OPERATIONS[$name])) {
            throw new RuntimeException('Vrsta zahtjeva nije dio službenog F1 WSDL v1.10.');
        }
        [$operation, $response, $action] = self::OPERATIONS[$name];
        return [
            'operation' => $operation,
            'response' => $response,
            'soapAction' => self::ACTION_BASE.$action,
        ];
    }

    public static function assertEndpoint(string $url, string $operation): void
    {
        if (!in_array($url, [self::EDUC, self::PROD], true)) {
            throw new RuntimeException('Nedopuštena adresa CIS servisa.');
        }
        if ($operation === 'provjera' && $url !== self::EDUC) {
            throw new RuntimeException('Operacija provjere računa dostupna je samo u EDUC okruženju.');
        }
        // A published ambiguous SOAPAction must not trigger an unintended production operation.
        if ($operation === 'prijaviRadnoVrijeme' && $url === self::PROD) {
            throw new RuntimeException('SOAPAction za prijavu radnog vremena zahtijeva službenu potvrdu prije produkcijske uporabe.');
        }
    }
}
