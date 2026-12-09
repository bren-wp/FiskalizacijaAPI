<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use InvalidArgumentException;

final class SoapEnvelope
{
    public static function wrap(string $xml): DOMDocument
    {
        if ($xml === '' || strlen($xml) > 4 * 1024 * 1024) {
            throw new InvalidArgumentException('Neispravna veličina XML zahtjeva.');
        }
        $request = new DOMDocument();
        if (!$request->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $request->doctype !== null || $request->documentElement === null) {
            throw new InvalidArgumentException('Neispravan XML zahtjev.');
        }
        $soap = new DOMDocument('1.0', 'UTF-8');
        $envelope = $soap->appendChild($soap->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'soapenv:Envelope'));
        $body = $envelope->appendChild($soap->createElementNS($envelope->namespaceURI, 'soapenv:Body'));
        $body->appendChild($soap->importNode($request->documentElement, true));
        return $soap;
    }
}
