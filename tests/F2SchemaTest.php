<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2SchemaValidator;
use PHPUnit\Framework\TestCase;

final class F2SchemaTest extends TestCase
{
    private function ubl(string $type): string
    {
        $line = $type === 'Invoice' ? 'InvoiceLine' : 'CreditNoteLine';
        return '<'.$type.' xmlns="urn:oasis:names:specification:ubl:schema:xsd:'.$type.'-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"><cbc:ID>TEST-1</cbc:ID><cbc:IssueDate>2026-12-09</cbc:IssueDate><cac:AccountingSupplierParty/><cac:AccountingCustomerParty/><cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="EUR">1.00</cbc:PayableAmount></cac:LegalMonetaryTotal><cac:'.$line.'><cbc:ID>1</cbc:ID><cbc:LineExtensionAmount currencyID="EUR">1.00</cbc:LineExtensionAmount><cac:Item/></cac:'.$line.'></'.$type.'>';
    }

    public function testOfficialInvoiceXsd(): void
    {
        F2SchemaValidator::validateUbl($this->ubl('Invoice'));
        self::assertTrue(true);
    }

    public function testOfficialCreditNoteXsd(): void
    {
        F2SchemaValidator::validateUbl($this->ubl('CreditNote'));
        self::assertTrue(true);
    }

    public function testRejectIncompleteUbl(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F2 dokument nije usklađen');
        F2SchemaValidator::validateUbl('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>');
    }

    public function testRejectMalformedXml(): void
    {
        $this->expectException(RuntimeException::class);
        F2SchemaValidator::validateUbl('<!DOCTYPE Invoice [<!ENTITY x "test">]><Invoice>&x;</Invoice>');
    }

    public function testRejectIncompleteFiscalizationSoap(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F2 dokument nije usklađen');
        F2SchemaValidator::validateFiscalSoap('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><EvidentirajERacunZahtjev xmlns="http://www.porezna-uprava.gov.hr/fin/2024/types/eFiskalizacija"/></s:Body></s:Envelope>');
    }

    public function testRejectIncompleteReportingSoap(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F2 dokument nije usklađen');
        F2SchemaValidator::validateFiscalSoap('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><EvidentirajNaplatuZahtjev xmlns="http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje"/></s:Body></s:Envelope>');
    }
}
