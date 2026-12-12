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

    public function testFractionalQuantityUsesExactCentRounding(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['lines'][0]['quantity']='1.5';
        $data['lines'][1]['quantity']='0.125';
        $xml=$builder->buildInvoice($data);
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        self::assertSame('1.5',$xp->evaluate('string((//cbc:InvoicedQuantity)[1])'));
        self::assertSame('0.125',$xp->evaluate('string((//cbc:InvoicedQuantity)[2])'));
        self::assertSame('1.52',$xp->evaluate('string((//cac:InvoiceLine/cbc:LineExtensionAmount)[1])'));
        self::assertSame('0.25',$xp->evaluate('string((//cac:InvoiceLine/cbc:LineExtensionAmount)[2])'));
        self::assertSame('0.41',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
        self::assertSame('2.18',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
    }

    public function testFixedPointQuantityRejectsInvalidInputs(): void
    {
        foreach ([0,'0.000','-1','1.0001','1e2',1.25,'1000000',null] as $value) {
            try {
                \Brendigo\Fiskalizacija\HrVatAmounts::quantityMilli($value);
                self::fail('Nepodržana količina mora biti odbijena.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        self::assertSame(152,\Brendigo\Fiskalizacija\HrVatAmounts::lineCents(1500,101));
        self::assertSame(38,\Brendigo\Fiskalizacija\HrVatAmounts::vatCents(152,25));
    }

    public function testZeroRatedAndStandardRatedGroupsRemainSeparate(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['lines'][]=['name'=>'Nulta stopa test','quantity'=>2,'unitPriceCents'=>100,'vatRate'=>0,'vatCategory'=>'Z','unitCode'=>'H87','kpd'=>'01.11.11'];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame(3,$xp->query('/*/cac:TaxTotal/cac:TaxSubtotal')->length);
            $z='/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:ID="Z"]';
            self::assertSame('HR:Z',$xp->evaluate('string('.$z.'/cac:TaxCategory/cbc:Name)'));
            self::assertSame('2.00',$xp->evaluate('string('.$z.'/cbc:TaxableAmount)'));
            self::assertSame('0.00',$xp->evaluate('string('.$z.'/cbc:TaxAmount)'));
            self::assertSame('10.29',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        }
    }

    public function testZeroRateRequiresExplicitCategoryAndRejectsMismatches(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach ([
            ['vatRate'=>0],
            ['vatRate'=>0,'vatCategory'=>'S'],
            ['vatRate'=>25,'vatCategory'=>'Z'],
            ['vatRate'=>0,'vatCategory'=>'E'],
            ['vatRate'=>0,'vatCategory'=>null],
            ['vatRate'=>0,'vatCategory'=>'Z','vatExemptionReasonCode'=>'VATEX-EU-O'],
        ] as $changes) {
            $data=$this->data();
            $data['lines'][0]=array_replace($data['lines'][0],$changes);
            try {
                $builder->buildInvoice($data);
                self::fail('Nepodržana kombinacija mora biti odbijena.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        self::assertSame(0,\Brendigo\Fiskalizacija\HrVatAmounts::vatCents(200,0));
    }

    public function testExemptionAndReverseChargeRemainSeparateFromZeroRate(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $base=['name'=>'Test','quantity'=>1,'unitPriceCents'=>100,'vatRate'=>0,'unitCode'=>'H87','kpd'=>'01.11.11'];
        $data['lines'][]=$base+['vatCategory'=>'Z'];
        $data['lines'][]=$base+['vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>'Oslobođenje PDV-a'];
        $data['lines'][]=$base+['vatCategory'=>'AE','vatExemptionReasonCode'=>'VATEX-EU-AE','vatExemptionReason'=>'Prijenos porezne obveze'];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xp->registerNamespace('ext','urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
            $xp->registerNamespace('hrextac','urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1');
            $hr='/*/ext:UBLExtensions/ext:UBLExtension/ext:ExtensionContent/hrextac:HRFISK20Data/hrextac:HRTaxTotal';
            self::assertSame(5,$xp->query('/*/cac:TaxTotal/cac:TaxSubtotal')->length);
            self::assertSame(5,$xp->query($hr.'/hrextac:HRTaxSubtotal')->length);
            self::assertSame('1.28',$xp->evaluate('string('.$hr.'/cbc:TaxAmount)'));
            foreach (['Z','E','AE'] as $category) {
                $group=$hr.'/hrextac:HRTaxSubtotal[hrextac:HRTaxCategory/cbc:ID="'.$category.'"]';
                self::assertSame('1.00',$xp->evaluate('string('.$group.'/cbc:TaxableAmount)'));
                self::assertSame('0.00',$xp->evaluate('string('.$group.'/cbc:TaxAmount)'));
                self::assertSame('HR:'.$category,$xp->evaluate('string('.$group.'/hrextac:HRTaxCategory/cbc:Name)'));
            }
            foreach (['Z','E','AE'] as $category) {
                $path='/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:ID="'.$category.'"]';
                self::assertSame('1.00',$xp->evaluate('string('.$path.'/cbc:TaxableAmount)'));
                self::assertSame('0.00',$xp->evaluate('string('.$path.'/cbc:TaxAmount)'));
            }
            self::assertSame('11.29',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        }
    }

    public function testExemptionRejectsMissingWrongOrConflictingReason(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach ([
            ['vatRate'=>0,'vatCategory'=>'AE','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>'Test'],
            ['vatRate'=>0,'vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-AE','vatExemptionReason'=>'Test'],
            ['vatRate'=>0,'vatCategory'=>'AE','vatExemptionReasonCode'=>'VATEX-EU-AE'],
            ['vatRate'=>0,'vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>"A\0B"],
        ] as $changes) {
            $data=$this->data();
            $data['lines'][0]=array_replace($data['lines'][0],$changes);
            try {
                $builder->buildInvoice($data);
                self::fail('Nepodržani razlog mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
        $data=$this->data();
        foreach (['Prvi razlog','Drugi razlog'] as $reason) {
            $data['lines'][]=array_replace($data['lines'][0],['vatRate'=>0,'vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>$reason]);
        }
        $this->expectException(InvalidArgumentException::class);
        $builder->buildInvoice($data);
    }

    public function testVatexClassificationMatchesBothPinnedContracts(): void
    {
        $root=dirname(__DIR__).'/resources/f2/contracts/';
        $codes=\Brendigo\Fiskalizacija\HrVatex::codes();
        foreach (['efiskalizacija/eFiskalizacijaSchema.xsd','eizvjestavanje/eIzvjestavanjeSchema.xsd'] as $path) {
            $doc=new DOMDocument();
            self::assertTrue($doc->load($root.$path,LIBXML_NONET));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('x','http://www.w3.org/2001/XMLSchema');
            $expected=[];
            foreach ($xp->query('//x:simpleType[@name="izuzecePdv"]//x:enumeration/@value') as $node) {
                if (str_starts_with($node->value,'VATEX-')) {
                    $expected[]=$node->value;
                }
            }
            sort($expected);
            self::assertSame($expected,$codes);
        }
        foreach ($codes as $code) {
            $classification=\Brendigo\Fiskalizacija\HrVatex::classify($code);
            self::assertSame($code,$classification['code']);
            self::assertNotSame('',$classification['family']);
            if ($classification['supportedDomestic']) {
                self::assertSame([$code,'Test'],\Brendigo\Fiskalizacija\HrVatAmounts::exemption($classification['category'],$code,'Test'));
            } else {
                try {
                    \Brendigo\Fiskalizacija\HrVatAmounts::exemption('E',$code,'Test');
                    self::fail('Nepodržani režim ne smije biti prihvaćen kao domaće oslobođenje.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
        self::assertSame('K',\Brendigo\Fiskalizacija\HrVatex::classify('VATEX-EU-IC')['category']);
        self::assertSame('G',\Brendigo\Fiskalizacija\HrVatex::classify('VATEX-EU-G')['category']);
        self::assertSame('O',\Brendigo\Fiskalizacija\HrVatex::classify('VATEX-EU-O')['category']);
        $this->expectException(InvalidArgumentException::class);
        \Brendigo\Fiskalizacija\HrVatex::classify('VATEX-EU-UNKNOWN');
    }

    public function testPriceBaseQuantityUsesExactRationalArithmetic(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['lines'][0]['priceBaseQuantity']=2;
        $data['lines'][0]['priceBaseUnitCode']='H87';
        $data['lines'][1]['priceBaseQuantity']='0.5';
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame('2',$xp->evaluate('string((//cac:Price/cbc:BaseQuantity)[1])'));
            self::assertSame('0.5',$xp->evaluate('string((//cac:Price/cbc:BaseQuantity)[2])'));
            self::assertSame('H87',$xp->evaluate('string((//cbc:BaseQuantity)[1]/@unitCode)'));
            self::assertSame('9.48',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount)'));
            self::assertSame('1.41',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            self::assertSame('10.89',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        }
        self::assertSame(152,\Brendigo\Fiskalizacija\HrVatAmounts::lineCents(3000,101,2000));
        self::assertSame(33,\Brendigo\Fiskalizacija\HrVatAmounts::lineCents(1000,100,3000));
    }

    public function testPriceBaseQuantityRejectsInvalidOrOverflowingValues(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach ([
            ['priceBaseQuantity'=>0],
            ['priceBaseQuantity'=>'0.0001'],
            ['priceBaseQuantity'=>1.5],
            ['priceBaseUnitCode'=>'H87'],
            ['priceBaseQuantity'=>2,'priceBaseUnitCode'=>'KGM'],
            ['quantity'=>100000,'unitPriceCents'=>100000000,'priceBaseQuantity'=>'0.001'],
        ] as $changes) {
            $data=$this->data();
            $data['lines'][0]=array_replace($data['lines'][0],$changes);
            try {
                $builder->buildInvoice($data);
                self::fail('Nepodržana osnovna količina mora biti odbijena.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testDocumentAllowanceAndChargeAdjustSeparateVatBases(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['adjustments']=[
            ['charge'=>true,'amountCents'=>50,'vatRate'=>13,'vatCategory'=>'S','reason'=>'Trošak obrade'],
            ['charge'=>false,'amountCents'=>100,'vatRate'=>25,'vatCategory'=>'S','reason'=>'Popust','reasonCode'=>'95'],
        ];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $p='/*/cac:LegalMonetaryTotal/';
            foreach (['LineExtensionAmount'=>'7.01','TaxExclusiveAmount'=>'6.51','AllowanceTotalAmount'=>'1.00','ChargeTotalAmount'=>'0.50','PayableAmount'=>'7.60'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string('.$p.'cbc:'.$name.')'));
            }
            self::assertSame('1.09',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            self::assertSame('2.03',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:Percent="25"]/cbc:TaxableAmount)'));
            self::assertSame('4.48',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:Percent="13"]/cbc:TaxableAmount)'));
        }
    }

    public function testDocumentAdjustmentRejectsUnsupportedOrExcessiveAmounts(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $base=['charge'=>false,'amountCents'=>100,'vatRate'=>25,'vatCategory'=>'S','reason'=>'Popust'];
        foreach ([
            ['amountCents'=>304],['amountCents'=>0],['amountCents'=>1.5],['vatRate'=>5],
            ['vatRate'=>0,'vatCategory'=>'E'],['reason'=>''],['reasonCode'=>'999'],['percent'=>10],
        ] as $changes) {
            $data=$this->data();
            $data['adjustments']=[array_replace($base,$changes)];
            try {
                $builder->buildInvoice($data);
                self::fail('Nepodržan popust mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testPercentageAndLineAdjustmentsUseExactArithmetic(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['lines'][0]['adjustments']=[['charge'=>false,'amountCents'=>30,'percent'=>10,'baseCents'=>303,'reason'=>'Popust']];
        $data['lines'][1]['adjustments']=[['charge'=>true,'amountCents'=>2,'reason'=>'Trošak']];
        $data['adjustments']=[
            ['charge'=>false,'amountCents'=>27,'percent'=>10,'baseCents'=>273,'vatRate'=>25,'vatCategory'=>'S','reason'=>'Popust'],
            ['charge'=>true,'amountCents'=>50,'percent'=>'12.5','baseCents'=>400,'vatRate'=>13,'vatCategory'=>'S','reason'=>'Trošak'],
        ];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame(4,$xp->query('//cac:AllowanceCharge')->length);
            self::assertSame(3,$xp->query('//cbc:MultiplierFactorNumeric')->length);
            self::assertSame('6.73',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount)'));
            self::assertSame('6.96',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount)'));
            self::assertSame('1.21',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            self::assertSame('8.17',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        }
        self::assertSame(1,\Brendigo\Fiskalizacija\HrVatAmounts::percentageCents(1,5000));
        self::assertSame(99999999999999,\Brendigo\Fiskalizacija\HrVatAmounts::percentageCents(99999999999999,10000));
    }

    public function testPercentageRejectsInconsistentAndUnsupportedInputs(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $base=['charge'=>false,'amountCents'=>30,'percent'=>10,'baseCents'=>303,'reason'=>'Popust'];
        foreach ([
            ['percent'=>10.0],['percent'=>'100.01'],['percent'=>'0.001'],['percent'=>'1e1'],
            ['baseCents'=>304],['baseCents'=>null],['amountCents'=>31],
            ['charge'=>false,'amountCents'=>304,'percent'=>100],
        ] as $changes) {
            $data=$this->data();
            $data['lines'][0]['adjustments']=[array_replace($base,$changes)];
            try {
                $builder->buildInvoice($data);
                self::fail('Nepodržana postotna prilagodba mora biti odbijena.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testExemptAndReverseChargeAdjustmentsRetainSeparateTaxProfiles(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $line=['name'=>'Test oslobođenja','quantity'=>2,'unitPriceCents'=>100,'vatRate'=>0,'unitCode'=>'H87','kpd'=>'01.11.11'];
        $data['lines'][]=$line+['vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>'Oslobođenje PDV-a',
            'adjustments'=>[['charge'=>false,'amountCents'=>20,'percent'=>10,'baseCents'=>200,'reason'=>'Popust stavke']]];
        $data['lines'][]=$line+['vatCategory'=>'AE','vatExemptionReasonCode'=>'VATEX-EU-AE','vatExemptionReason'=>'Prijenos porezne obveze',
            'adjustments'=>[['charge'=>true,'amountCents'=>30,'reason'=>'Trošak stavke']]];
        $data['adjustments']=[
            ['charge'=>false,'amountCents'=>18,'percent'=>10,'baseCents'=>180,'vatRate'=>0,'vatCategory'=>'E','reason'=>'Popust E','reasonCode'=>'95'],
            ['charge'=>true,'amountCents'=>10,'vatRate'=>0,'vatCategory'=>'E','reason'=>'Trošak E'],
            ['charge'=>false,'amountCents'=>23,'percent'=>10,'baseCents'=>230,'vatRate'=>0,'vatCategory'=>'AE','reason'=>'Popust AE'],
            ['charge'=>true,'amountCents'=>20,'vatRate'=>0,'vatCategory'=>'AE','reason'=>'Trošak AE'],
        ];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xp->registerNamespace('hrextac','urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1');
            foreach (['E'=>['1.72','VATEX-EU-132'],'AE'=>['2.27','VATEX-EU-AE']] as $category=>[$base,$code]) {
                $p='/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:ID="'.$category.'"]';
                $hr='//hrextac:HRTaxSubtotal[hrextac:HRTaxCategory/cbc:ID="'.$category.'"]';
                self::assertSame($base,$xp->evaluate('string('.$p.'/cbc:TaxableAmount)'));
                self::assertSame($base,$xp->evaluate('string('.$hr.'/cbc:TaxableAmount)'));
                self::assertSame('0.00',$xp->evaluate('string('.$p.'/cbc:TaxAmount)'));
                self::assertSame(2,$xp->query('/*/cac:AllowanceCharge/cac:TaxCategory[cbc:ID="'.$category.'" and cbc:TaxExemptionReasonCode="'.$code.'"]')->length);
            }
            foreach (['LineExtensionAmount'=>'11.11','AllowanceTotalAmount'=>'0.41','ChargeTotalAmount'=>'0.30','TaxExclusiveAmount'=>'11.00','PayableAmount'=>'12.28'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:'.$name.')'));
            }
            self::assertSame('1.28',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
        }
        // A caller cannot attach a different tax reason to an adjustment.
        $data['adjustments'][0]['vatExemptionReasonCode']='VATEX-EU-AE';
        $this->expectException(InvalidArgumentException::class);
        $builder->buildInvoice($data);
    }

    public function testOutOfScopeUblHasNoVatIdentifiersOrRates(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['outOfScope']=true;
        foreach ($data['lines'] as &$line) {
            unset($line['vatRate']);
            $line['vatCategory']='O';
            $line['vatExemptionReasonCode']='VATEX-EU-O';
            $line['vatExemptionReason']='Nije predmet PDV-a';
        }
        unset($line);
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame(0,$xp->query('//cac:PartyTaxScheme | //cbc:Percent')->length);
            self::assertSame(2,$xp->query('//cac:PartyLegalEntity/cbc:CompanyID')->length);
            foreach ($xp->query('/*/cac:AccountingSupplierParty/cac:Party | /*/cac:AccountingCustomerParty/cac:Party') as $party) {
                $endpoint=$xp->evaluate('string(cbc:EndpointID)',$party);
                self::assertSame($endpoint,$xp->evaluate('string(cac:PartyIdentification/cbc:ID)',$party));
                self::assertSame($endpoint,$xp->evaluate('string(cac:PartyLegalEntity/cbc:CompanyID)',$party));
                self::assertSame('9934',$xp->evaluate('string(cac:PartyIdentification/cbc:ID/@schemeID)',$party));
            }
            self::assertSame(1,$xp->query('/*/cac:TaxTotal/cac:TaxSubtotal')->length);
            self::assertSame('O',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:ID)'));
            self::assertSame('HR:O',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:Name)'));
            self::assertSame('VATEX-EU-O',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReasonCode)'));
            self::assertSame('0.00',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            self::assertSame('7.01',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        }
    }

    public function testOutOfScopeRejectsMixedRatesAndImplicitActivation(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['outOfScope']=true;
        foreach ($data['lines'] as &$line) {
            unset($line['vatRate']);
            $line['vatCategory']='O';
            $line['vatExemptionReasonCode']='VATEX-EU-O';
            $line['vatExemptionReason']='Nije predmet PDV-a';
        }
        unset($line);
        $mixed=$data;
        $mixed['lines'][0]['vatCategory']='S';
        $rated=$data;
        $rated['lines'][0]['vatRate']=0;
        $implicit=$data;
        unset($implicit['outOfScope']);
        $wrongCode=$data;
        $wrongCode['lines'][0]['vatExemptionReasonCode']='VATEX-EU-AE';
        $adjusted=$data;
        $adjusted['lines'][0]['adjustments']=[['charge'=>false,'amountCents'=>304,'reason'=>'Popust']];
        $ratedAdjustment=$data;
        $ratedAdjustment['adjustments']=[['charge'=>false,'amountCents'=>1,'vatRate'=>0,'vatCategory'=>'O','reason'=>'Popust']];
        $mixedAdjustment=$data;
        $mixedAdjustment['adjustments']=[['charge'=>false,'amountCents'=>1,'vatCategory'=>'Z','reason'=>'Popust']];
        foreach ([$mixed,$rated,$implicit,$wrongCode,$adjusted,$ratedAdjustment,$mixedAdjustment] as $invalid) {
            try {
                $builder->buildInvoice($invalid);
                self::fail('Nepodržan O profil mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testOutOfScopeFixedAndPercentageAdjustmentsStayOutsideVat(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $data=$this->data();
        $data['outOfScope']=true;
        foreach ($data['lines'] as &$line) {
            unset($line['vatRate']);
            $line['vatCategory']='O';
            $line['vatExemptionReasonCode']='VATEX-EU-O';
            $line['vatExemptionReason']='Nije predmet PDV-a';
        }
        unset($line);
        $data['lines'][0]['adjustments']=[['charge'=>false,'amountCents'=>30,'percent'=>10,'baseCents'=>303,'reason'=>'Popust stavke']];
        $data['lines'][1]['adjustments']=[['charge'=>true,'amountCents'=>2,'reason'=>'Trošak stavke']];
        $data['adjustments']=[
            ['charge'=>false,'amountCents'=>67,'percent'=>10,'baseCents'=>673,'vatCategory'=>'O','reason'=>'Popust dokumenta'],
            ['charge'=>true,'amountCents'=>50,'vatCategory'=>'O','reason'=>'Trošak dokumenta'],
        ];
        foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame(0,$xp->query('//cbc:Percent | //cac:PartyTaxScheme')->length);
            self::assertSame(4,$xp->query('//cac:AllowanceCharge')->length);
            self::assertSame(2,$xp->query('/*/cac:AllowanceCharge/cac:TaxCategory[cbc:ID="O" and cbc:Name="HR:O" and cbc:TaxExemptionReasonCode="VATEX-EU-O"]')->length);
            foreach (['LineExtensionAmount'=>'6.73','AllowanceTotalAmount'=>'0.67','ChargeTotalAmount'=>'0.50','TaxExclusiveAmount'=>'6.56','PayableAmount'=>'6.56'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:'.$name.')'));
            }
            self::assertSame('6.56',$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount)'));
            self::assertSame('0.00',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
        }
        $data['adjustments'][0]['baseCents']=674;
        $this->expectException(InvalidArgumentException::class);
        $builder->buildInvoice($data);
    }

    private function crossBorderData(string $category): array
    {
        $data=$this->data();
        $data['crossBorder']=$category;
        $data['deliveryCountry']=$category==='K'?'SI':'CH';
        $data['deliveryDate']='2026-12-09';
        $data['customer']=['country'=>$data['deliveryCountry'],'endpointScheme'=>'0088','endpointId'=>'1234567890128',
            'name'=>'CI strani kupac','street'=>'Test 1','city'=>'Test','postalCode'=>'1000'];
        if ($category==='K') {
            $data['customer']['vatId']='SI12345679';
        }
        foreach ($data['lines'] as &$line) {
            $line['vatCategory']=$category;
            $line['vatRate']=0;
            $line['vatExemptionReasonCode']=$category==='K'?'VATEX-EU-IC':'VATEX-EU-G';
            $line['vatExemptionReason']=$category==='K'?'Isporuka unutar EU':'Izvoz izvan EU';
        }
        unset($line);
        return $data;
    }

    public function testCrossBorderKAndGKeepForeignIdentityAndDelivery(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach (['K','G'] as $category) {
            $data=$this->crossBorderData($category);
            foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
                $doc=new DOMDocument();
                self::assertTrue($doc->loadXML($xml));
                $xp=new DOMXPath($doc);
                $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
                $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
                $party='/*/cac:AccountingCustomerParty/cac:Party';
                self::assertSame('1234567890128',$xp->evaluate('string('.$party.'/cbc:EndpointID)'));
                self::assertSame('0088',$xp->evaluate('string('.$party.'/cbc:EndpointID/@schemeID)'));
                self::assertSame($data['customer']['vatId']??'',$xp->evaluate('string('.$party.'/cac:PartyTaxScheme/cbc:CompanyID)'));
                self::assertSame($data['deliveryCountry'],$xp->evaluate('string(/*/cac:Delivery/cac:DeliveryLocation/cac:Address/cac:Country/cbc:IdentificationCode)'));
                self::assertSame('2026-12-09',$xp->evaluate('string(/*/cac:Delivery/cbc:ActualDeliveryDate)'));
                self::assertSame('HR:'.$category,$xp->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:Name)'));
                self::assertSame('0.00',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
                self::assertSame('7.01',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
            }
        }
    }

    public function testCrossBorderRejectsInvalidOrMixedIdentity(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        $base=$this->crossBorderData('K');
        $bad=[];
        foreach (['country'=>'HR','vatId'=>'SI12345678','endpointId'=>'1234567890129','endpointScheme'=>'9934','oib'=>'11111111119'] as $key=>$value) {
            $data=$base;
            $data['customer'][$key]=$value;
            $bad[]=$data;
        }
        $bad[]=array_replace($base,['deliveryCountry'=>'CH']);
        $bad[]=array_replace($base,['deliveryDate'=>'2026-02-30']);
        $data=$base;
        $data['lines'][0]['vatCategory']='G';
        $bad[]=$data;
        $data=$base;
        $data['lines'][0]['vatExemptionReasonCode']='VATEX-EU-G';
        $bad[]=$data;
        $data=$base;
        unset($data['crossBorder']);
        $bad[]=$data;
        foreach ($bad as $invalid) {
            try {
                $builder->buildInvoice($invalid);
                self::fail('Nepodržan prekogranični profil mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testEuropeanVatIdentityAndGlnValidation(): void
    {
        $class=\Brendigo\Fiskalizacija\EuropeanVatIdentity::class;
        self::assertSame(['AT','BE','DE','DK','EE','FI','GR','HU','IT','LT','LU','PL','PT','SE','SI','SK'],$class::supportedCountries());
        foreach (['AT'=>'ATU12345675','DE'=>'DE123456788','SI'=>'SI12345679'] as $country=>$vat) {
            $class::assertVat($country,$vat);
            self::assertTrue(true);
            $bad=substr($vat,0,-1).((int)substr($vat,-1)+1)%10;
            foreach ([$bad,strtolower($vat),$vat.' ','HR'.substr($vat,2)] as $invalid) {
                try {
                    $class::assertVat($country,$invalid);
                    self::fail('Neispravan PDV identifikator mora biti odbijen.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
        $class::assertGln('1234567890128');
        foreach (['0000000000000','1234567890129','1234567890128 '] as $invalid) {
            try {
                $class::assertGln($invalid);
                self::fail('Neispravan GLN mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testCrossBorderAdditionalCountriesAndAdjustments(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach (['AT'=>'ATU12345675','DE'=>'DE123456788','SI'=>'SI12345679','CH'=>null] as $country=>$vat) {
            $category=$country==='CH'?'G':'K';
            $data=$this->crossBorderData($category);
            $data['customer']['country']=$country;
            $data['deliveryCountry']=$country;
            if ($vat!==null) {
                $data['customer']['vatId']=$vat;
            }
            $data['lines'][0]['adjustments']=[['charge'=>false,'amountCents'=>30,'percent'=>10,'baseCents'=>303,'reason'=>'Popust stavke']];
            $data['lines'][1]['adjustments']=[['charge'=>true,'amountCents'=>2,'reason'=>'Trošak stavke']];
            $data['adjustments']=[
                ['charge'=>false,'amountCents'=>67,'percent'=>10,'baseCents'=>673,'vatRate'=>0,'vatCategory'=>$category,'reason'=>'Popust dokumenta'],
                ['charge'=>true,'amountCents'=>50,'vatRate'=>0,'vatCategory'=>$category,'reason'=>'Trošak dokumenta'],
            ];
            foreach ([$builder->buildInvoice($data),$builder->buildCreditNote($data)] as $xml) {
                $doc=new DOMDocument();
                self::assertTrue($doc->loadXML($xml));
                $xp=new DOMXPath($doc);
                $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
                $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
                self::assertSame($country,$xp->evaluate('string(/*/cac:Delivery/cac:DeliveryLocation/cac:Address/cac:Country/cbc:IdentificationCode)'));
                self::assertSame($vat??'',$xp->evaluate('string(/*/cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'));
                self::assertSame(4,$xp->query('//cac:AllowanceCharge')->length);
                self::assertSame(2,$xp->query('/*/cac:AllowanceCharge/cac:TaxCategory[cbc:ID="'.$category.'" and cbc:Name="HR:'.$category.'"]')->length);
                self::assertSame('6.73',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount)'));
                self::assertSame('6.56',$xp->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
                self::assertSame('0.00',$xp->evaluate('string(/*/cac:TaxTotal/cbc:TaxAmount)'));
            }
            foreach (['vatCategory'=>'Z','vatRate'=>25,'baseCents'=>674] as $field=>$value) {
                $invalid=$data;
                $invalid['adjustments'][0][$field]=$value;
                try {
                    $builder->buildInvoice($invalid);
                    self::fail('Neusklađena prilagodba mora biti odbijena.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
    }

    public function testViesFormatCoverageIsSeparateFromChecksumSupport(): void
    {
        $class=\Brendigo\Fiskalizacija\EuropeanVatIdentity::class;
        $formats=['AT'=>'U12345678','BE'=>'0123456789','BG'=>'123456789','CY'=>'12345678M',
            'CZ'=>'12345678','DE'=>'123456789','DK'=>'12345678','EE'=>'123456789','EL'=>'123456789',
            'ES'=>'X1234567W','FI'=>'12345678','FR'=>'AB123456789','HR'=>'11111111119',
            'HU'=>'12345678','IE'=>'1234567AB','IT'=>'12345678912','LT'=>'123456789123',
            'LU'=>'12345678','LV'=>'12345678912','MT'=>'12345678','NL'=>'123456789B12',
            'PL'=>'1234567891','PT'=>'123456789','RO'=>'12','SE'=>'123456789123','SI'=>'12345678',
            'SK'=>'1234567891','XI'=>'123456789001'];
        self::assertSame(array_keys($formats),$class::viesPrefixes());
        self::assertSame(['AT','BE','DE','DK','EE','FI','GR','HU','IT','LT','LU','PL','PT','SE','SI','SK'],$class::supportedCountries());
        foreach ($formats as $prefix=>$number) {
            $class::assertViesFormat($prefix,$prefix.$number);
            foreach ([$prefix.$number.' ',$prefix.'!',strtolower($prefix).$number] as $invalid) {
                try {
                    $class::assertViesFormat($prefix,$invalid);
                    self::fail('Neispravan VIES format mora biti odbijen.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $class::assertViesFormat('GB','GB123456789');
    }

    public function testViesResponseParserRejectsAmbiguousOrUncorrelatedResults(): void
    {
        // Offline fixtures only. No requests to the Commission or real taxpayer data.
        $parse=new ReflectionMethod(\Brendigo\Fiskalizacija\ViesClient::class,'parse');
        $xml='<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            .'<checkVatResponse xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">'
            .'<countryCode>SI</countryCode><vatNumber>12345679</vatNumber><requestDate>2026-12-11+01:00</requestDate>'
            .'<valid>true</valid><name>Test</name><address>Test</address></checkVatResponse></s:Body></s:Envelope>';
        self::assertSame(['countryCode'=>'SI','vatNumber'=>'12345679','requestDate'=>'2026-12-11+01:00','valid'=>true],
            $parse->invoke(null,$xml,'SI','12345679'));
        self::assertFalse($parse->invoke(null,str_replace('<valid>true','<valid>false',$xml),'SI','12345679')['valid']);
        foreach ([
            str_replace('12345679','12345678',$xml),
            str_replace('<countryCode>SI','<countryCode>DE',$xml),
            str_replace('<valid>true</valid>','<valid>true</valid><valid>false</valid>',$xml),
            str_replace('<valid>true</valid>','<valid>yes</valid>',$xml),
            str_replace('2026-12-11','2026-02-30',$xml),
            str_replace('2026-12-11+01:00','2026-12-11+15:00',$xml),
            str_replace('urn:ec.europa.eu:taxud:vies:services:checkVat:types','urn:foreign',$xml),
            '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.$xml,
            str_repeat('x',65537),
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault/></s:Body></s:Envelope>',
        ] as $invalid) {
            try {
                $parse->invoke(null,$invalid,'SI','12345679');
                self::fail('Neispravan odgovor ne smije potvrditi registraciju.');
            } catch (RuntimeException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testExtendedNationalVatChecksAndCrossBorderDocuments(): void
    {
        $class=\Brendigo\Fiskalizacija\EuropeanVatIdentity::class;
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach (['BE'=>'BE0123456749','DK'=>'DK12345674','EE'=>'EE101234568','FI'=>'FI12345671','LU'=>'LU12345613','PL'=>'PL1234567883','PT'=>'PT501234560'] as $country=>$vat) {
            $class::assertVat($country,$vat);
            $data=$this->crossBorderData('K');
            $data['customer']['country']=$country;
            $data['customer']['vatId']=$vat;
            $data['deliveryCountry']=$country;
            $xml=$builder->buildInvoice($data);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($xml));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame($country,$xp->evaluate('string(/*/cac:Delivery/cac:DeliveryLocation/cac:Address/cac:Country/cbc:IdentificationCode)'));
            self::assertSame($vat,$xp->evaluate('string(/*/cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'));
            $invalid=substr($vat,0,-1).((int)substr($vat,-1)+1)%10;
            foreach ([$invalid,$vat.' ',strtolower($vat)] as $bad) {
                try {
                    $class::assertVat($country,$bad);
                    self::fail('Neispravan nacionalni identifikator mora biti odbijen.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
    }

    public function testViesApproxRequestAndConsultationResponse(): void
    {
        $class=\Brendigo\Fiskalizacija\ViesClient::class;
        $request=new ReflectionMethod($class,'requestXml');
        $xml=$request->invoke(null,'SI','12345679','HR','11111111119');
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        self::assertSame('checkVatApprox',$doc->documentElement->localName);
        self::assertSame(['countryCode','vatNumber','requesterCountryCode','requesterVatNumber'],
            array_map(static fn($node)=>$node->localName,iterator_to_array($doc->documentElement->childNodes)));
        $parse=new ReflectionMethod($class,'parse');
        $response='<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            .'<checkVatApproxResponse xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">'
            .'<countryCode>SI</countryCode><vatNumber>12345679</vatNumber><requestDate>2026-12-11</requestDate>'
            .'<valid>true</valid><traderName>CI fixture</traderName><traderNameMatch>3</traderNameMatch>'
            .'<requestIdentifier>TEST-CONSULTATION</requestIdentifier></checkVatApproxResponse></s:Body></s:Envelope>';
        self::assertSame(['countryCode'=>'SI','vatNumber'=>'12345679','requestDate'=>'2026-12-11','valid'=>true,'requestIdentifier'=>'TEST-CONSULTATION'],
            $parse->invoke(null,$response,'SI','12345679',true));
        $negative=str_replace(['<valid>true','TEST-CONSULTATION'],['<valid>false',''],$response);
        self::assertSame(['countryCode'=>'SI','vatNumber'=>'12345679','requestDate'=>'2026-12-11','valid'=>false,'requestIdentifier'=>null],
            $parse->invoke(null,$negative,'SI','12345679',true));
        foreach ([
            str_replace('TEST-CONSULTATION','',$response),
            str_replace('<requestIdentifier>TEST-CONSULTATION</requestIdentifier>','',$response),
            str_replace('</requestIdentifier>','</requestIdentifier><requestIdentifier>OTHER</requestIdentifier>',$response),
            str_replace('<traderNameMatch>3','<traderNameMatch>4',$response),
            str_replace('12345679','12345678',$response),
            str_replace('checkVatApproxResponse','checkVatResponse',$response),
        ] as $invalid) {
            try {
                $parse->invoke(null,$invalid,'SI','12345679',true);
                self::fail('Neispravan VIES odgovor konzultacije mora biti odbijen.');
            } catch (RuntimeException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testSixAdditionalCrossBorderCountriesAndLocalOib(): void
    {
        $class=\Brendigo\Fiskalizacija\EuropeanVatIdentity::class;
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach (['GR'=>'EL012345670','HU'=>'HU12345676','IT'=>'IT12345670017','LT'=>'LT123456715','SE'=>'SE556123456701','SK'=>'SK2021234567'] as $country=>$vat) {
            $class::assertVat($country,$vat);
            $data=$this->crossBorderData('K');
            $data['customer']['country']=$country;
            $data['customer']['vatId']=$vat;
            $data['deliveryCountry']=$country;
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($builder->buildInvoice($data)));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            self::assertSame($country,$xp->evaluate('string(/*/cac:Delivery/cac:DeliveryLocation/cac:Address/cac:Country/cbc:IdentificationCode)'));
            self::assertSame($vat,$xp->evaluate('string(/*/cac:AccountingCustomerParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID)'));
            $pos=$country==='SE'?11:strlen($vat)-1;
            $invalid=substr_replace($vat,(string)(((int)$vat[$pos]+1)%10),$pos,1);
            foreach ([$invalid,$vat.' ',strtolower($vat)] as $bad) {
                try {
                    $class::assertVat($country,$bad);
                    self::fail('Neispravan nacionalni VAT mora biti odbijen.');
                } catch (InvalidArgumentException $e) {
                    self::assertNotSame('',$e->getMessage());
                }
            }
        }
        $class::assertVat('LT','LT123456789011');
        $class::assertVat('HR','HR11111111119');
        $class::assertOib('11111111119');
        self::assertNotContains('HR',$class::supportedCountries());
        foreach (['supplier','customer','operatorOib'] as $field) {
            $data=$this->data();
            $data['outOfScope']=true;
            foreach ($data['lines'] as &$line) {
                unset($line['vatRate']);
                $line['vatCategory']='O';
                $line['vatExemptionReasonCode']='VATEX-EU-O';
                $line['vatExemptionReason']='Nije predmet PDV-a';
            }
            unset($line);
            if ($field==='operatorOib') {
                $data[$field]='11111111118';
            } else {
                $data[$field]['oib']='11111111118';
            }
            try {
                $builder->buildInvoice($data);
                self::fail('Neispravan OIB mora biti odbijen i za O profil.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('OIB',$e->getMessage());
            }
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

    public function testKpdTransitionRejectsInvalidCodeBeforeSchematron(): void
    {
        $builder=new UblDocumentBuilder(new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar'));
        foreach ([['2026-12-31','06.10.10'],['2027-01-01','06.10.11'],['2027-01-01','01.1'],['2027-02-29','01.11.11']] as [$date,$code]) {
            foreach (['buildInvoice','buildCreditNote'] as $method) {
                $data=$this->data();
                $data['issueDate']=$date;
                $data['dueDate']='2027-03-31';
                $data['lines'][0]['kpd']=$code;
                try {
                    $builder->$method($data);
                    self::fail('Neispravan KPD mora biti odbijen.');
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString('KPD',$e->getMessage());
                }
            }
        }
    }
}
