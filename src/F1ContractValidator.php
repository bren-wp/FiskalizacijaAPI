<?php
declare(strict_types=1);

namespace Nticaric\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** F1 contract validation using the verified, local v1.10 schema. */
final class F1ContractValidator
{
    private const HASHES = [
        'FiskalizacijaSchema.xsd' => 'cb353823699e5f84f22f8b3bc7092c9442b7750edc95f10df7f650001dbb0a4c',
        'xmldsig-core-schema.xsd' => 'b5dc8ff871278af321723ce0ea0489ee8a3b95e282254f9fd774f91ed4fc0932',
    ];

    public static function validateSoap(string $xml): void
    {
        if ($xml === '' || strlen($xml) > 4 * 1024 * 1024) {
            throw new RuntimeException('Neispravna veličina F1 poruke.');
        }
        // EDUC and PROD use byte-identical XSDs. WSDL endpoint is not used.
        $dir = dirname(__DIR__).'/resources/f1/v1.10/EDUC/schema/';
        foreach (self::HASHES as $file => $hash) {
            if (!is_file($dir.$file) || !is_readable($dir.$file)
                || !hash_equals($hash, hash_file('sha256', $dir.$file) ?: '')) {
                throw new RuntimeException('Nedostaje ili je izmijenjena službena F1 XSD v1.10. Uvezite provjerene pakete.');
            }
        }
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) {
            throw new RuntimeException('Neispravan SOAP XML.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        $nodes = $xp->query('/s:Envelope/s:Body/*');
        if ($xp->query('/s:Envelope/s:Body')->length !== 1 || $nodes->length !== 1) {
            throw new RuntimeException('Nejednoznačna SOAP poruka.');
        }
        $message = new DOMDocument();
        $message->appendChild($message->importNode($nodes->item(0), true));
        if (!@$message->schemaValidate($dir.'FiskalizacijaSchema.xsd')) {
            throw new RuntimeException('F1 poruka nije usklađena sa službenom XSD v1.10.');
        }
    }
}
