<?php namespace Nticaric\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use Exception;

class ResponseParser
{
    private $document;
    private $xpath;

    public function __construct($response)
    {
        if (!is_string($response) || strlen($response) > 4 * 1024 * 1024) {
            throw new Exception('Neispravna veličina SOAP odgovora.');
        }
        $this->document = new DOMDocument();
        if (!$this->document->loadXML($response, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $this->document->doctype !== null) {
            throw new Exception('Neispravan SOAP odgovor.');
        }
        $this->xpath = new DOMXPath($this->document);
        // Register the namespaces used in the SOAP response
        $this->xpath->registerNamespace('soap', 'http://schemas.xmlsoap.org/soap/envelope/');
        $this->xpath->registerNamespace('tns', 'http://www.apis-it.hr/fin/2012/types/f73');
        if ($this->xpath->query('/soap:Envelope/soap:Body')->length !== 1
            || $this->xpath->query('/soap:Envelope/soap:Body/*')->length !== 1) {
            throw new Exception('SOAP odgovor mora sadržavati jedno tijelo i jednu poruku.');
        }
        if ($this->xpath->query('/soap:Envelope/soap:Body/soap:Fault')->length !== 0) {
            throw new Exception('SOAP servis vratio je grešku.');
        }
    }

    /**
     * Vraća JIR tek nakon provjere potpisa i korelacije s poslanim zahtjevom.
     * getJir() ostaje naslijeđeni parser i ne potvrđuje autentičnost.
     */
    public function getVerifiedJir(string $trustedPem, string $expectedMessageId): string
    {
        if ($expectedMessageId === '') {
            throw new Exception('Nedostaje identifikator poslanog zahtjeva.');
        }
        // Revalidate the structure, even if a legacy caller modified the exposed DOM.
        $snapshot = new self($this->document->saveXML());
        $body = $snapshot->body();
        if ($body->namespaceURI !== 'http://www.apis-it.hr/fin/2012/types/f73'
            || $body->localName !== 'RacunOdgovor') {
            throw new Exception('Neočekivana vrsta fiskalnog odgovora.');
        }
        ResponseSignatureVerifier::verify($body, $trustedPem);
        $ids = $snapshot->query('/soap:Envelope/soap:Body/tns:RacunOdgovor/tns:Zaglavlje/tns:IdPoruke');
        if ($ids->length !== 1 || !hash_equals($expectedMessageId, $ids->item(0)->textContent)) {
            throw new Exception('Fiskalni odgovor ne odgovara poslanom zahtjevu.');
        }
        return $snapshot->getJir();
    }

    public function getJir()
    {
        $query   = '/soap:Envelope/soap:Body/tns:RacunOdgovor/tns:Jir';
        $entries = $this->xpath->query($query);
        if ($this->xpath->query('/soap:Envelope/soap:Body/tns:RacunOdgovor/tns:Greske')->length !== 0) {
            throw new Exception('Fiskalizacijski odgovor sadrži greške.');
        }
        if ($entries->length === 1 && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $entries->item(0)->nodeValue)) {
            return $entries->item(0)->nodeValue;
        }
        throw new Exception('U odgovoru nije pronađen valjan JIR.');
    }

    public function body()
    {
        // Query for the SOAP body
        $query   = '/soap:Envelope/soap:Body/*';
        $entries = $this->xpath->query($query);

        if ($entries->length === 1) {
            // Return the first child node's value within the SOAP body
            return $entries->item(0);
        }

        throw new Exception('SOAP odgovor nema valjano tijelo.');
    }

    public function document()
    {
        return $this->document;
    }

    public function query($query)
    {
        return $this->xpath->query($query);
    }
}
