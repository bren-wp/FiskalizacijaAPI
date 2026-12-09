<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Lokalna strukturna XSD validacija službenih F2 dokumenata.
 * Uspjeh nije dokaz CIUS/Schematron sukladnosti, potpisa ili zaprimanja računa.
 */
final class F2SchemaValidator
{
    private const PROFILES = [
        'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2' => ['ubl21/maindoc/UBL-Invoice-2.1.xsd', ['Invoice']],
        'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2' => ['ubl21/maindoc/UBL-CreditNote-2.1.xsd', ['CreditNote']],
        'http://www.porezna-uprava.gov.hr/fin/2024/types/eFiskalizacija' => ['efiskalizacija/eFiskalizacijaSchema.xsd', ['EvidentirajERacunZahtjev', 'EvidentirajERacunOdgovor']],
        'http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje' => ['eizvjestavanje/eIzvjestavanjeSchema.xsd', [
            'EvidentirajNaplatuZahtjev', 'EvidentirajNaplatuOdgovor',
            'EvidentirajOdbijanjeZahtjev', 'EvidentirajOdbijanjeOdgovor',
            'EvidentirajIsporukuZaKojuNijeIzdanERacunZahtjev', 'EvidentirajIsporukuZaKojuNijeIzdanERacunOdgovor',
            'OvlastenjaFiskalizacijeZahtjev', 'OvlastenjaFiskalizacijeOdgovor',
        ]],
    ];
    private const DS_HASH = 'b5dc8ff871278af321723ce0ea0489ee8a3b95e282254f9fd774f91ed4fc0932';

    private static function parse(string $xml): DOMDocument
    {
        if ($xml === '' || strlen($xml) > 16 * 1024 * 1024) {
            throw new RuntimeException('Neispravna veličina F2 XML dokumenta.');
        }
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null || $doc->documentElement === null) {
            throw new RuntimeException('Neispravan F2 XML dokument.');
        }
        return $doc;
    }

    public static function validateUbl(string $xml): void
    {
        $doc = self::parse($xml);
        if (!in_array($doc->documentElement->namespaceURI, array_slice(array_keys(self::PROFILES), 0, 2), true)) {
            throw new RuntimeException('Očekuje se UBL 2.1 Invoice ili CreditNote.');
        }
        self::validate($doc);
    }

    public static function validateFiscalSoap(string $xml): void
    {
        $doc = self::parse($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        $nodes = $xp->query('/s:Envelope/s:Body/*');
        if ($xp->query('/s:Envelope/s:Body')->length !== 1 || $nodes->length !== 1
            || !in_array($nodes->item(0)->namespaceURI, array_slice(array_keys(self::PROFILES), 2), true)) {
            throw new RuntimeException('Očekuje se jednoznačna F2 SOAP poruka.');
        }
        $message = new DOMDocument();
        $message->appendChild($message->importNode($nodes->item(0), true));
        self::validate($message);
    }

    private static function verifiedBytes(string $path, string $hash): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Nedostaje lokalna F2 shema.');
        }
        $bytes = file_get_contents($path, false, null, 0, 20 * 1024 * 1024 + 1);
        if ($bytes === false || strlen($bytes) > 20 * 1024 * 1024 || !hash_equals($hash, hash('sha256', $bytes))) {
            throw new RuntimeException('Integritet lokalne XML sheme nije potvrđen.');
        }
        return $bytes;
    }

    private static function validate(DOMDocument $doc): void
    {
        $profile = self::PROFILES[$doc->documentElement->namespaceURI] ?? null;
        if ($profile === null || !in_array($doc->documentElement->localName, $profile[1], true)) {
            throw new RuntimeException('Nepodržana vrsta F2 dokumenta.');
        }
        $root = dirname(__DIR__).'/resources/f2';
        $manifest = json_decode(file_get_contents($root.'/contracts.json'), true, 512, JSON_THROW_ON_ERROR);
        $schema = $profile[0];
        $directory = explode('/', $schema)[0];
        $files = [];
        foreach ($manifest as $name => $digest) {
            if (str_starts_with($name, $directory.'/') && str_ends_with($name, '.xsd')) {
                if (!preg_match('~^[A-Za-z0-9_-]+/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.xsd$~D', $name)) {
                    throw new RuntimeException('Neispravna putanja F2 sheme.');
                }
                $files[$name] = self::verifiedBytes($root.'/contracts/'.$name, $digest);
            }
        }
        if (!isset($files[$schema])) {
            throw new RuntimeException('Nedostaje ugovor za odabranu F2 poruku.');
        }
        if ($directory !== 'ubl21') {
            // The supplied F2 ZIPs omit their imported XMLDSig schema.
            $files[$directory.'/xmldsig-core-schema.xsd'] = self::verifiedBytes(
                dirname(__DIR__).'/resources/f1/v1.10/EDUC/schema/xmldsig-core-schema.xsd', self::DS_HASH
            );
        }
        $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'brendigo-xsd-'.bin2hex(random_bytes(16));
        if (!mkdir($temp, 0700)) {
            throw new RuntimeException('Nije moguće pripremiti izoliranu validaciju.');
        }
        try {
            foreach ($files as $name => $bytes) {
                $destination = $temp.'/'.$name;
                if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0700, true)) {
                    throw new RuntimeException('Nije moguće pripremiti lokalne XSD ovisnosti.');
                }
                if (file_put_contents($destination, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('Nije moguće zapisati provjerenu XSD shemu.');
                }
            }
            // Only hash-verified official schemas, with local imports, are compiled.
            foreach (array_keys($files) as $name) {
                $schemaDoc = new DOMDocument();
                if (!$schemaDoc->load($temp.'/'.$name, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
                    || ($schemaDoc->doctype !== null && ($schemaDoc->doctype->systemId !== '' || $schemaDoc->doctype->publicId !== ''))) {
                    throw new RuntimeException('Neispravna službena XSD ovisnost.');
                }
                $xp = new DOMXPath($schemaDoc);
                $xp->registerNamespace('x', 'http://www.w3.org/2001/XMLSchema');
                foreach ($xp->query('//x:import/@schemaLocation | //x:include/@schemaLocation | //x:redefine/@schemaLocation') as $location) {
                    if (!preg_match('~^(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.xsd$~D', $location->value)) {
                        throw new RuntimeException('Udaljena XSD ovisnost nije dopuštena.');
                    }
                    $resolved = realpath(dirname($temp.'/'.$name).'/'.$location->value);
                    if ($resolved === false || !str_starts_with($resolved, $temp.DIRECTORY_SEPARATOR)
                        || !isset($files[substr($resolved, strlen($temp)+1)])) {
                        throw new RuntimeException('Nedostaje verificirana lokalna XSD ovisnost.');
                    }
                }
            }
            if (!@$doc->schemaValidate($temp.'/'.$schema)) {
                throw new RuntimeException('F2 dokument nije usklađen sa službenom XSD shemom.');
            }
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($temp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $path) {
                $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
            }
            rmdir($temp);
        }
    }
}
