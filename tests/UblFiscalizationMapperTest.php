<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\HrSchematronValidator;
use Brendigo\Fiskalizacija\UblDocumentBuilder;
use PHPUnit\Framework\TestCase;

final class UblFiscalizationMapperTest extends TestCase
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

    public function testIncomingAndOutgoingMappingWithRealSignature(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $builder=new UblDocumentBuilder($validator);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach (['I'=>$builder->buildInvoice($this->data()),'U'=>$builder->buildCreditNote($this->data())] as $direction=>$ubl) {
            $soap=$mapper->prepare([$ubl],$direction,'mapping-'.$direction,false,$key,$pem);
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/eFiskalizacija');
            self::assertSame($direction,$xp->evaluate('string(//f:vrstaERacuna)'));
            self::assertSame('8.29',$xp->evaluate('string(//f:iznosSPdv)'));
            self::assertSame('1.28',$xp->evaluate('string(//f:DokumentUkupanIznos/f:pdv)'));
            self::assertSame(2,$xp->query('//f:StavkaERacuna')->length);
            self::assertSame('01.11.11',$xp->evaluate('string((//f:identifikatorKlasifikacije)[1])'));
        }
    }
    public function testFractionalQuantityMapsToFiscalizationAndReporting(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['lines'][0]['quantity']='1.5';
        $data['lines'][1]['quantity']='0.125';
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','fractional-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'fractional-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            self::assertSame('1.5',$xp->evaluate('string((//f:kolicina)[1])'));
            self::assertSame('0.125',$xp->evaluate('string((//f:kolicina)[2])'));
            self::assertSame('2.18',$xp->evaluate('string(//f:iznosSPdv)'));
            self::assertSame('0.41',$xp->evaluate('string(//f:DokumentUkupanIznos/f:pdv)'));
        }
    }

    public function testMixedZeroRateMapsToBothContractsWithoutTaxLoss(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['lines'][]=['name'=>'Nulta stopa test','quantity'=>2,'unitPriceCents'=>100,'vatRate'=>0,'vatCategory'=>'Z','unitCode'=>'H87','kpd'=>'01.11.11'];
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','zero-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'zero-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            $z='//f:RaspodjelaPdv[f:kategorijaPdv="Z"]';
            self::assertSame(1,$xp->query($z)->length);
            self::assertSame('HR:Z',$xp->evaluate('string('.$z.'/f:hrOznakaKategorijaPdv)'));
            self::assertSame('0',$xp->evaluate('string('.$z.'/f:stopa)'));
            self::assertSame('2.00',$xp->evaluate('string('.$z.'/f:oporeziviIznos)'));
            self::assertSame('0.00',$xp->evaluate('string('.$z.'/f:iznosPoreza)'));
            self::assertSame('HR:Z',$xp->evaluate('string(//*[f:artiklKategorijaPdv="Z"]/f:artiklHrOznakaKategorijaPdv)'));
            self::assertSame('10.29',$xp->evaluate('string(//f:iznosSPdv)'));
        }
        foreach (['HR:PDV25','HR:E'] as $wrongCode) {
            $invalid=str_replace('>HR:Z</cbc:Name>','>'.$wrongCode.'</cbc:Name>',$ubl);
            self::assertNotSame($ubl,$invalid);
            try {
                $mapper->prepare([$invalid],'I','zero-invalid',false,$key,$pem);
                self::fail('Nepodudarna HR oznaka ne smije biti prihvaćena.');
            } catch (RuntimeException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testExemptionAndReverseChargeReasonsMapToBothF2Contracts(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $base=['name'=>'Test','quantity'=>1,'unitPriceCents'=>100,'vatRate'=>0,'unitCode'=>'H87','kpd'=>'01.11.11'];
        $data['lines'][]=$base+['vatCategory'=>'Z'];
        $data['lines'][]=$base+['vatCategory'=>'E','vatExemptionReasonCode'=>'VATEX-EU-132','vatExemptionReason'=>'Oslobođenje PDV-a'];
        $data['lines'][]=$base+['vatCategory'=>'AE','vatExemptionReasonCode'=>'VATEX-EU-AE','vatExemptionReason'=>'Prijenos porezne obveze'];
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','exempt-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'exempt-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            self::assertSame(5,$xp->query('//f:RaspodjelaPdv')->length);
            foreach (['E'=>['VATEX-EU-132','Oslobođenje PDV-a'],'AE'=>['VATEX-EU-AE','Prijenos porezne obveze']] as $category=>[$code,$reason]) {
                $p='//f:RaspodjelaPdv[f:kategorijaPdv="'.$category.'"]';
                self::assertSame($code,$xp->evaluate('string('.$p.'/f:razlogOslobodenja)'));
                self::assertSame($reason,$xp->evaluate('string('.$p.'/f:tekstRazlogaOslobodenja)'));
                self::assertSame('0.00',$xp->evaluate('string('.$p.'/f:iznosPoreza)'));
            }
            self::assertSame('11.29',$xp->evaluate('string(//f:iznosSPdv)'));
        }
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($ubl));
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xp->registerNamespace('hrextac','urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1');
        $baseNode=$xp->query('//hrextac:HRTaxSubtotal[hrextac:HRTaxCategory/cbc:ID="E"]/cbc:TaxableAmount')->item(0);
        self::assertInstanceOf(DOMElement::class,$baseNode);
        $baseNode->textContent='1.01';
        try {
            $mapper->prepare([$doc->saveXML()],'I','hr-invalid',false,$key,$pem);
            self::fail('Nepodudarna HR osnovica mora biti odbijena.');
        } catch (RuntimeException $e) {
            self::assertSame('HR porezna skupina ne odgovara UBL raspodjeli.',$e->getMessage());
        }
        $baseNode->textContent='1.00';
        $sub=$baseNode->parentNode;
        $extra=$doc->createElementNS('urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1','hrextac:UnexpectedFiscalData','1');
        $sub->appendChild($extra);
        try {
            $mapper->prepare([$doc->saveXML()],'I','hr-extra',false,$key,$pem);
            self::fail('Nepoznati HR podatak ne smije biti zanemaren.');
        } catch (RuntimeException $e) {
            self::assertNotSame('',$e->getMessage());
        }
        $sub->removeChild($extra);
        $line=$xp->query('//cac:ClassifiedTaxCategory[cbc:ID="AE"]/cbc:TaxExemptionReason')->item(0);
        self::assertInstanceOf(DOMElement::class,$line);
        $line->textContent='Drugi razlog';
        $this->expectException(RuntimeException::class);
        $mapper->prepare([$doc->saveXML()],'I','exempt-invalid',false,$key,$pem);
    }

    public function testPriceBaseQuantityMapsWithoutLosingUnitsOrRounding(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['lines'][0]['priceBaseQuantity']=2;
        $data['lines'][0]['priceBaseUnitCode']='H87';
        $data['lines'][1]['priceBaseQuantity']='0.5';
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','base-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'base-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            self::assertSame('2',$xp->evaluate('string((//f:artiklOsnovnaKolicina)[1])'));
            self::assertSame('0.5',$xp->evaluate('string((//f:artiklOsnovnaKolicina)[2])'));
            self::assertSame('H87',$xp->evaluate('string(//f:artiklJedinicaMjereZaOsnovnuKolicinu)'));
            self::assertSame(1,$xp->query('//f:artiklJedinicaMjereZaOsnovnuKolicinu')->length);
            self::assertSame('10.89',$xp->evaluate('string(//f:iznosSPdv)'));
            self::assertSame('1.41',$xp->evaluate('string(//f:DokumentUkupanIznos/f:pdv)'));
        }
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($ubl));
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $base=$xp->query('//cbc:BaseQuantity')->item(0);
        self::assertInstanceOf(DOMElement::class,$base);
        $base->textContent='3';
        $this->expectException(RuntimeException::class);
        $mapper->prepare([$doc->saveXML()],'I','base-invalid',false,$key,$pem);
    }

    public function testDocumentAdjustmentsMapToBothF2Contracts(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['adjustments']=[
            ['charge'=>true,'amountCents'=>50,'vatRate'=>13,'vatCategory'=>'S','reason'=>'Trošak obrade'],
            ['charge'=>false,'amountCents'=>100,'vatRate'=>25,'vatCategory'=>'S','reason'=>'Popust','reasonCode'=>'95'],
        ];
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','adjust-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'adjust-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            foreach (['neto'=>'7.01','popust'=>'1.00','trosak'=>'0.50','iznosBezPdv'=>'6.51','pdv'=>'1.09','iznosSPdv'=>'7.60'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string(//f:DokumentUkupanIznos/f:'.$name.')'));
            }
            self::assertSame('95',$xp->evaluate('string(//f:DokumentPopust/f:razlogPopusta)'));
            self::assertSame('Popust',$xp->evaluate('string(//f:DokumentPopust/f:tekstRazlogaPopusta)'));
            self::assertSame('0.50',$xp->evaluate('string(//f:DokumentTrosak/f:iznosTrosak)'));
            self::assertSame('HR:PDV13',$xp->evaluate('string(//f:DokumentTrosak/f:hrOznakaPorezneKategorije)'));
        }
        $invalid=str_replace('>1.00</cbc:AllowanceTotalAmount>','>1.01</cbc:AllowanceTotalAmount>',$ubl);
        self::assertNotSame($ubl,$invalid);
        $this->expectException(RuntimeException::class);
        $mapper->prepare([$invalid],'I','adjust-invalid',false,$key,$pem);
    }

    public function testPercentageAndLineAdjustmentsMapVerifiedNetToBothContracts(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['lines'][0]['adjustments']=[['charge'=>false,'amountCents'=>30,'percent'=>10,'baseCents'=>303,'reason'=>'Popust']];
        $data['lines'][1]['adjustments']=[['charge'=>true,'amountCents'=>2,'reason'=>'Trošak']];
        $data['adjustments']=[
            ['charge'=>false,'amountCents'=>27,'percent'=>10,'baseCents'=>273,'vatRate'=>25,'vatCategory'=>'S','reason'=>'Popust'],
            ['charge'=>true,'amountCents'=>50,'percent'=>'12.5','baseCents'=>400,'vatRate'=>13,'vatCategory'=>'S','reason'=>'Trošak'],
        ];
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','percent-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'percent-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            foreach (['neto'=>'6.73','popust'=>'0.27','trosak'=>'0.50','iznosBezPdv'=>'6.96','pdv'=>'1.21','iznosSPdv'=>'8.17'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string(//f:DokumentUkupanIznos/f:'.$name.')'));
            }
            self::assertSame('2.73',$xp->evaluate('string((//f:StavkaERacuna/f:neto | //f:StavkaRacuna/f:neto)[1])'));
            self::assertSame('4.00',$xp->evaluate('string((//f:StavkaERacuna/f:neto | //f:StavkaRacuna/f:neto)[2])'));
            self::assertSame(1,$xp->query('//f:DokumentPopust')->length);
            self::assertSame(1,$xp->query('//f:DokumentTrosak')->length);
        }
        // 10% of 3.04 still rounds to 0.30; the base nevertheless must equal the line's initial net.
        $invalid=str_replace('>3.03</cbc:BaseAmount>','>3.04</cbc:BaseAmount>',$ubl);
        self::assertNotSame($ubl,$invalid);
        $this->expectException(RuntimeException::class);
        $mapper->prepare([$invalid],'I','percent-invalid',false,$key,$pem);
    }

    public function testExemptAndReverseChargeAdjustmentsMapToBothF2Contracts(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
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
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([
            'eFiskalizacija'=>$mapper->prepare([$ubl],'I','ea-adjust-1',false,$key,$pem),
            'eIzvjestavanje'=>$mapper->prepareUnissuedSupply([$ubl],'ea-adjust-2',false,$key,$pem),
        ] as $namespace=>$soap) {
            \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap));
            $xp=new DOMXPath($doc);
            $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/'.$namespace);
            foreach (['E'=>['1.72','VATEX-EU-132','Oslobođenje PDV-a','0.18','0.10'],'AE'=>['2.27','VATEX-EU-AE','Prijenos porezne obveze','0.23','0.20']] as $category=>[$base,$code,$reason,$discount,$charge]) {
                $group='//f:RaspodjelaPdv[f:kategorijaPdv="'.$category.'"]';
                $cost='//f:DokumentTrosak[f:kategorijaPdv="'.$category.'"]';
                $allowance='//f:DokumentPopust[f:kategorijaPdv="'.$category.'"]';
                self::assertSame($base,$xp->evaluate('string('.$group.'/f:oporeziviIznos)'));
                self::assertSame('0.00',$xp->evaluate('string('.$group.'/f:iznosPoreza)'));
                self::assertSame($code,$xp->evaluate('string('.$group.'/f:razlogOslobodenja)'));
                self::assertSame($code,$xp->evaluate('string('.$cost.'/f:razlogOslobodenjaPdv)'));
                self::assertSame($reason,$xp->evaluate('string('.$cost.'/f:tekstRazlogaOslobodenjaPdv)'));
                self::assertSame('HR:'.$category,$xp->evaluate('string('.$cost.'/f:hrOznakaPorezneKategorije)'));
                self::assertSame($charge,$xp->evaluate('string('.$cost.'/f:iznosTrosak)'));
                self::assertSame($discount,$xp->evaluate('string('.$allowance.'/f:iznosPopust)'));
            }
            foreach (['neto'=>'11.11','popust'=>'0.41','trosak'=>'0.30','iznosBezPdv'=>'11.00','pdv'=>'1.28','iznosSPdv'=>'12.28'] as $name=>$value) {
                self::assertSame($value,$xp->evaluate('string(//f:DokumentUkupanIznos/f:'.$name.')'));
            }
        }
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($ubl));
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $reason=$xp->query('/*/cac:AllowanceCharge[cbc:ChargeIndicator="true"]/cac:TaxCategory[cbc:ID="E"]/cbc:TaxExemptionReason')->item(0);
        self::assertInstanceOf(DOMElement::class,$reason);
        $reason->textContent='Drugi razlog';
        $this->expectException(RuntimeException::class);
        $mapper->prepare([$doc->saveXML()],'I','ea-adjust-invalid',false,$key,$pem);
    }

    public function testOutOfScopeCannotBeSilentlyMappedToEitherF2Contract(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['outOfScope']=true;
        foreach ($data['lines'] as &$line) {
            unset($line['vatRate']);
            $line['vatCategory']='O';
            $line['vatExemptionReasonCode']='VATEX-EU-O';
            $line['vatExemptionReason']='Nije predmet PDV-a';
        }
        unset($line);
        $data['adjustments']=[['charge'=>true,'amountCents'=>50,'vatCategory'=>'O','reason'=>'Trošak dokumenta']];
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([false,true] as $report) {
            try {
                if ($report) {
                    $mapper->prepareUnissuedSupply([$ubl],'o-report',false,$key,$pem);
                } else {
                    $mapper->prepare([$ubl],'I','o-fiscal',false,$key,$pem);
                }
                self::fail('O profil još nije dopušten za F2 mapiranje.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('UBL-only',$e->getMessage());
            }
        }
    }

    public function testCrossBorderProfilesCannotBeSilentlyMappedToF2(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach (['K','G'] as $category) {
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
            $data['adjustments']=[['charge'=>true,'amountCents'=>50,'vatRate'=>0,'vatCategory'=>$category,'reason'=>'Trošak dokumenta']];
            $ubl=(new UblDocumentBuilder($validator))->buildInvoice($data);
            foreach ([false,true] as $report) {
                try {
                    if ($report) {
                        $mapper->prepareUnissuedSupply([$ubl],'cross-report',false,$key,$pem);
                    } else {
                        $mapper->prepare([$ubl],'I','cross-fiscal',false,$key,$pem);
                    }
                    self::fail('Prekogranični profil ne smije biti potpisan za F2.');
                } catch (RuntimeException $e) {
                    self::assertStringContainsString('UBL-only',$e->getMessage());
                }
            }
        }
    }

    public function testInconsistentMonetaryTotalsRejected(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $ubl=(new UblDocumentBuilder($validator))->buildInvoice($this->data());
        $ubl=str_replace('>8.29</cbc:PayableAmount>','>8.30</cbc:PayableAmount>',$ubl);
        self::assertStringContainsString('>8.30</cbc:PayableAmount>',$ubl);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        $this->expectException(RuntimeException::class);
        (new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator))->prepare([$ubl],'I','mapping-invalid',false,$key,$pem);
    }
    public function testUnissuedSupplyUsesOfficialReportingContract(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $builder=new UblDocumentBuilder($validator);
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        $soap=$mapper->prepareUnissuedSupply([$builder->buildInvoice($this->data()),$builder->buildCreditNote($this->data())],'supply-1',false,$key,$pem);
        \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
        $context=\Brendigo\Fiskalizacija\F2SoapClient::requestContext($soap);
        self::assertSame('EvidentirajIsporukuZaKojuNijeIzdanERacunOdgovor',$context['response']);
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($soap));
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('f','http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje');
        self::assertSame('IR',$xp->evaluate('string(//f:vrstaRacuna)'));
        self::assertSame(2,$xp->query('//f:Racun')->length);
        self::assertSame(4,$xp->query('//f:StavkaRacuna')->length);
        self::assertSame('EUR',$xp->evaluate('string((//f:valutaRacuna)[1])'));
        self::assertSame('8.29',$xp->evaluate('string((//f:iznosSPdv)[1])'));
        self::assertSame('TEST-0',$xp->evaluate('string(//f:PrethodniRacun/f:brojDokumenta)'));
    }

    /** @dataProvider invalidImportedKpdCases */
    public function testKpdTransitionRejectsInvalidCodeInImportedUbl(string $issueDate,string $code,string $expectedMessage,bool $localGuard): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['issueDate']=$issueDate;
        $data['dueDate']='2027-01-31';
        $xml=(new UblDocumentBuilder($validator))->buildInvoice($data);
        $xml=str_replace('>01.11.11</cbc:ItemClassificationCode>','>'.$code.'</cbc:ItemClassificationCode>',$xml,$replaced);
        self::assertSame(1,$replaced);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        try {
            $mapper->prepare([$xml],'I','kpd-invalid',false,$key,$pem);
            self::fail('Neispravan KPD mora biti odbijen prije potpisivanja.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($expectedMessage,$e->getMessage());
            if ($localGuard) {
                self::assertInstanceOf(InvalidArgumentException::class,$e->getPrevious());
                self::assertStringContainsString('brisana je',$e->getPrevious()->getMessage());
            }
        }
    }

    public static function invalidImportedKpdCases(): array
    {
        return [
            // The pinned official catalogue rejects newly introduced codes first.
            'premature code rejected by Schematron'=>['2026-12-31','06.10.10','HR-BR-CL-2',false],
            // Derived dated membership rejects the removed code before mapping.
            'removed code rejected by dated Schematron'=>['2027-01-01','06.10.11','HR-BR-CL-2',false],
        ];
    }

    public function testNewKpdCodePassesUblAndFiscalMappingIn2027(): void
    {
        $validator=new HrSchematronValidator('/usr/bin/java','/usr/share/java/Saxon-HE.jar');
        $data=$this->data();
        $data['issueDate']='2027-01-01';
        $data['dueDate']='2027-01-31';
        $data['lines'][0]['kpd']='06.10.10';
        $xml=(new UblDocumentBuilder($validator))->buildInvoice($data);
        self::assertStringContainsString('>06.10.10</cbc:ItemClassificationCode>',$xml);
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        $mapper=new \Brendigo\Fiskalizacija\UblFiscalizationMapper($validator);
        $soap=$mapper->prepare([$xml],'I','kpd-2027-valid',false,$key,$pem);
        \Brendigo\Fiskalizacija\F2XadesVerifier::verify($soap,$pem);
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($soap));
        $xp=new DOMXPath($doc);
        self::assertSame('06.10.10',$xp->evaluate('string((//*[local-name()="identifikatorKlasifikacije"])[1])'));
    }
}
