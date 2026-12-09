<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\HrSchematronValidator;
use Brendigo\Fiskalizacija\UblDocumentBuilder;
use PHPUnit\Framework\TestCase;

final class UblDocumentBuilderTest extends TestCase
{
    private function data(): array
    {
        $party = ['oib'=>'11111111119','name'=>'CI test','street'=>'Test 1','city'=>'Zagreb','postalCode'=>'10000'];
        return ['id'=>'TEST-1','profile'=>'P1','issueDate'=>'2026-12-09','issueTime'=>'12:00:00','dueDate'=>'2026-12-30',
            'supplier'=>$party,'customer'=>$party,'operatorOib'=>'11111111119','operatorName'=>'CI test',
            'iban'=>'HR1210010051863000160','originalId'=>'TEST-0','originalDate'=>'2026-12-01',
            'lines'=>[
                ['name'=>'Test & item','quantity'=>3,'unitPriceCents'=>101,'vatRate'=>25,'unitCode'=>'H87','kpd'=>'01.11.11'],
                ['name'=>'Test 2','quantity'=>2,'unitPriceCents'=>199,'vatRate'=>13,'unitCode'=>'H87','kpd'=>'01.11.12'],
            ]];
    }

    public function testInvoiceAndCreditNoteHaveExactTotals(): void
    {
        $builder = new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach ([$builder->buildInvoice($this->data()), $builder->buildCreditNote($this->data())] as $xml) {
            $doc = new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp = new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame('7.01', $xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount)'));
            self::assertSame('1.28', $xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            self::assertSame('8.29', $xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
            self::assertStringContainsString('Test &amp; item', $xml);
        }
    }

    public function testUnsupportedVatRateRejected(): void
    {
        $builder = new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data = $this->data();
        $data['lines'][0]['vatRate'] = 10;
        $this->expectException(InvalidArgumentException::class);
        $builder->buildInvoice($data);
    }
}
