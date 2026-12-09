<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\HrSchematronValidator;
use PHPUnit\Framework\TestCase;

final class HrSchematronTest extends TestCase
{
    public function testOfficialBusinessRulesAreExecuted(): void
    {
        $validator = new HrSchematronValidator('/usr/bin/java', '/usr/share/java/Saxon-HE.jar');
        $xml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"><cbc:ID>TEST 1</cbc:ID><cbc:IssueDate>2026-12-09</cbc:IssueDate><cac:AccountingSupplierParty/><cac:AccountingCustomerParty/><cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="EUR">1.00</cbc:PayableAmount></cac:LegalMonetaryTotal><cac:InvoiceLine><cbc:ID>1</cbc:ID><cbc:LineExtensionAmount currencyID="EUR">1.00</cbc:LineExtensionAmount><cac:Item><cac:CommodityClassification><cbc:ItemClassificationCode listID="CG">INVALID</cbc:ItemClassificationCode></cac:CommodityClassification></cac:Item></cac:InvoiceLine></Invoice>';
        $errors = $validator->violations($xml);
        $ids = array_column($errors, 'id');
        self::assertContains('HR-BR-1', $ids);
        self::assertContains('HR-BR-2', $ids);
        self::assertContains('HR-BR-5', $ids);
        self::assertContains('HR-BR-CL-2', $ids);
    }

    public function testMissingRuntimeFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        new HrSchematronValidator('/nonexistent/java', '/nonexistent/saxon.jar');
    }
}
