<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use DOMXPath;
use DateTimeImmutable;
use DateTimeZone;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** Mapiranje ograničenog domaćeg EUR/S/Z/E/AE profila bez gubitka poreznih iznosa. */
final class UblFiscalizationMapper
{
    private const NS = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eFiskalizacija';

    private const REPORT_NS = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';

    public function __construct(private HrSchematronValidator $validator) {}

    private static function add(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $el = $parent->ownerDocument->createElementNS($parent->namespaceURI, 'f:'.$name);
        if ($value !== null) {
            $el->appendChild($parent->ownerDocument->createTextNode($value));
        }
        return $parent->appendChild($el);
    }

    private static function one(DOMXPath $xp, DOMElement $node, string $path): DOMElement
    {
        $nodes = $xp->query($path, $node);
        if ($nodes->length !== 1 || !$nodes->item(0) instanceof DOMElement) {
            throw new RuntimeException('Nedostaje ili je nejednoznačno UBL polje: '.$path);
        }
        return $nodes->item(0);
    }

    private static function value(DOMXPath $xp, DOMElement $node, string $path): string
    {
        $el = self::one($xp, $node, $path);
        if ($el->childElementCount !== 0 || trim($el->textContent) === '') {
            throw new RuntimeException('Neispravno UBL polje: '.$path);
        }
        return trim($el->textContent);
    }

    private static function fields(DOMXPath $xp, DOMElement $from, DOMElement $to, array $fields): void
    {
        foreach ($fields as $name => $path) {
            self::add($to, $name, self::value($xp, $from, $path));
        }
    }

    private static function optional(DOMXPath $xp, DOMElement $from, DOMElement $to, string $name, string $path): void
    {
        if ($xp->query($path, $from)->length > 0) {
            self::add($to, $name, self::value($xp, $from, $path));
        }
    }

    private static function cents(string $value): int
    {
        if (!preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', $value, $m)) {
            throw new RuntimeException('Iznos izvan podržanog profila.');
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '', 2, '0');
    }

    private static function money(DOMXPath $xp, DOMElement $from, DOMElement $to, string $name, string $path): int
    {
        $el = self::one($xp, $from, $path);
        if ($el->getAttribute('currencyID') !== 'EUR') {
            throw new RuntimeException('Podržani su samo EUR iznosi.');
        }
        $value = self::value($xp,$from,$path);
        $cents = self::cents($value);
        self::add($to,$name,intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT));
        return $cents;
    }

    /** Read fixed or percentage adjustment, without accepting unrepresented monetary fields. */
    private static function adjustmentData(DOMXPath $xp,DOMElement $node,int $rate,string $category,bool $document): array
    {
        $indicator=self::value($xp,$node,'cbc:ChargeIndicator');
        if (!in_array($indicator,['false','0','true','1'],true)) {
            throw new RuntimeException('Neispravan indikator troška.');
        }
        $charge=in_array($indicator,['true','1'],true);
        $code=$xp->query('./cbc:AllowanceChargeReasonCode',$node)->length===0?null:self::value($xp,$node,'cbc:AllowanceChargeReasonCode');
        $reason=self::value($xp,$node,'cbc:AllowanceChargeReason');
        $amountNode=self::one($xp,$node,'cbc:Amount');
        if ($amountNode->getAttribute('currencyID')!=='EUR') {
            throw new RuntimeException('Popust ili trošak mora biti u EUR.');
        }
        $amount=self::cents(self::value($xp,$node,'cbc:Amount'));
        $hasPercent=$xp->query('./cbc:MultiplierFactorNumeric',$node)->length!==0;
        $hasBase=$xp->query('./cbc:BaseAmount',$node)->length!==0;
        if ($hasPercent!==$hasBase || $node->childElementCount!==3+($code===null?0:1)+($document?1:0)+($hasPercent?2:0)) {
            throw new RuntimeException('Nepodržana struktura popusta ili troška.');
        }
        $base=null;
        try {
            HrVatAmounts::adjustment($amount,$rate,$category,$charge,$reason,$code);
            if ($hasPercent) {
                $baseNode=self::one($xp,$node,'cbc:BaseAmount');
                if ($baseNode->getAttribute('currencyID')!=='EUR') {
                    throw new RuntimeException('Osnovica popusta ili troška mora biti u EUR.');
                }
                $base=self::cents(self::value($xp,$node,'cbc:BaseAmount'));
                $points=HrVatAmounts::percentageBasisPoints(self::value($xp,$node,'cbc:MultiplierFactorNumeric'));
                if (HrVatAmounts::percentageCents($base,$points)!==$amount) {
                    throw new RuntimeException('Postotak, osnovica i iznos prilagodbe nisu usklađeni.');
                }
            }
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Nepodržan popust ili trošak.',0,$e);
        }
        return [$charge,$amount,$reason,$code,$base];
    }

    private static function party(DOMXPath $xp, DOMElement $from, DOMElement $to): void
    {
        self::fields($xp,$from,$to,['ime'=>'cac:Party/cac:PartyLegalEntity/cbc:RegistrationName']);
        $id = self::value($xp,$from,'cac:Party/cac:PartyTaxScheme/cbc:CompanyID');
        if (!preg_match('/^HR([0-9]{11})$/D',$id,$m)
            || self::value($xp,$from,'cac:Party/cbc:EndpointID') !== $m[1]
            || self::value($xp,$from,'cac:Party/cac:PostalAddress/cac:Country/cbc:IdentificationCode') !== 'HR') {
            throw new RuntimeException('Podržane su jednoznačne domaće PDV stranke.');
        }
        try {
            EuropeanVatIdentity::assertOib($m[1]);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Neispravan OIB UBL stranke.',0,$e);
        }
        self::add($to,'oibPorezniBroj',$m[1]);
    }

    private static function taxProfile(DOMXPath $xp,DOMElement $cat,bool $hr=false): array
    {
        $rate=self::value($xp,$cat,'cbc:Percent');
        if (!preg_match('/^(0|5|13|25)(?:\.0{1,10})?$/D',$rate,$parts)) {
            throw new RuntimeException('Nepodržana stopa PDV-a.');
        }
        $rate=(int)$parts[1];
        $category=self::value($xp,$cat,'cbc:ID');
        $code=$xp->query('./cbc:TaxExemptionReasonCode',$cat)->length===0?null:self::value($xp,$cat,'cbc:TaxExemptionReasonCode');
        $reason=$xp->query('./cbc:TaxExemptionReason',$cat)->length===0?null:self::value($xp,$cat,'cbc:TaxExemptionReason');
        try {
            [$category,$hrCode]=HrVatAmounts::category($rate,$category);
            [$code,$reason]=HrVatAmounts::exemption($category,$code,$reason);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Nepodržana porezna kategorija ili razlog oslobođenja.',0,$e);
        }
        if (self::value($xp,$cat,'cbc:Name')!==$hrCode || self::value($xp,$cat,$hr?'hrextac:HRTaxScheme/cbc:ID':'cac:TaxScheme/cbc:ID')!=='VAT') {
            throw new RuntimeException('Nepodudarna HR porezna oznaka.');
        }
        if ($hr) {
            $scheme=self::one($xp,$cat,'hrextac:HRTaxScheme');
            if ($cat->childElementCount!==($code===null?4:6) || $scheme->childElementCount!==1) {
                throw new RuntimeException('Nepodržan dodatni podatak HR porezne kategorije.');
            }
        }
        return [$rate,$category,$hrCode,$code,$reason];
    }

    /** Accept only the supported HR breakdown, never silently discard other extension semantics. */
    private static function verifyHrBreakdown(DOMXPath $xp, DOMElement $root, array $groups, array $profiles, int $vat): void
    {
        $extensions=$xp->query('./ext:UBLExtensions',$root);
        if ($xp->query('//*[local-name()="UBLExtensions"]')->length!==$extensions->length) {
            throw new RuntimeException('Nepodržana ugniježđena ili nepoznata UBL ekstenzija.');
        }
        if ($extensions->length===0 && !isset($groups['E:0'])) {
            return;
        }
        $container=self::one($xp,$root,'ext:UBLExtensions');
        $extension=self::one($xp,$container,'ext:UBLExtension');
        $content=self::one($xp,$extension,'ext:ExtensionContent');
        $data=self::one($xp,$content,'hrextac:HRFISK20Data');
        $tax=self::one($xp,$data,'hrextac:HRTaxTotal');
        foreach ([$container,$extension,$content,$data] as $node) {
            if ($node->childElementCount!==1) {
                throw new RuntimeException('Nepodržana UBL ekstenzija ili dodatni HR podatak.');
            }
        }
        $amount=self::one($xp,$tax,'cbc:TaxAmount');
        $subtotals=$xp->query('./hrextac:HRTaxSubtotal',$tax);
        if ($amount->getAttribute('currencyID')!=='EUR' || self::cents(self::value($xp,$tax,'cbc:TaxAmount'))!==$vat
            || $subtotals->length!==count($groups) || $tax->childElementCount!==count($groups)+1) {
            throw new RuntimeException('HR ukupni PDV ili raspodjela nisu usklađeni.');
        }
        $seen=[];
        foreach ($subtotals as $sub) {
            if ($sub->childElementCount!==3) {
                throw new RuntimeException('Nepodržan dodatni podatak HR porezne skupine.');
            }
            $profile=self::taxProfile($xp,self::one($xp,$sub,'hrextac:HRTaxCategory'),true);
            [$rate,$category]=$profile;
            $group=$category.':'.$rate;
            $base=self::one($xp,$sub,'cbc:TaxableAmount');
            $amount=self::one($xp,$sub,'cbc:TaxAmount');
            if (isset($seen[$group]) || ($profiles[$group]??null)!==$profile
                || $base->getAttribute('currencyID')!=='EUR' || $amount->getAttribute('currencyID')!=='EUR'
                || self::cents(self::value($xp,$sub,'cbc:TaxableAmount'))!==$groups[$group]
                || self::cents(self::value($xp,$sub,'cbc:TaxAmount'))!==HrVatAmounts::vatCents($groups[$group],$rate)) {
                throw new RuntimeException('HR porezna skupina ne odgovara UBL raspodjeli.');
            }
            $seen[$group]=true;
        }
    }

    public function prepare(array $documents,string $direction,string $id,bool $copy,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        return $this->prepareBatch($documents,$direction,$id,$copy,$key,$certificate,false);
    }

    /** Source documents are internal representations, not evidence of issued eInvoices. */
    public function prepareUnissuedSupply(array $documents,string $id,bool $copy,OpenSSLAsymmetricKey $key,string $certificate): string
    {
        return $this->prepareBatch($documents,'I',$id,$copy,$key,$certificate,true);
    }

    private function prepareBatch(array $documents,string $direction,string $id,bool $copy,OpenSSLAsymmetricKey $key,string $certificate,bool $report): string
    {
        if (PHP_INT_SIZE < 8 || !array_is_list($documents) || count($documents)<1 || count($documents)>100
            || !in_array($direction,['I','U'],true) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D',$id)) {
            throw new RuntimeException('Neispravan F2 paket, smjer ili identifikator.');
        }
        $doc = new DOMDocument('1.0','UTF-8');
        $namespace=$report?self::REPORT_NS:self::NS;
        $operation=$report?'EvidentirajIsporukuZaKojuNijeIzdanERacunZahtjev':'EvidentirajERacunZahtjev';
        $root = $doc->appendChild($doc->createElementNS($namespace,'f:'.$operation));
        $root->setAttributeNS($namespace,'f:id',$id);
        $header = self::add($root,'Zaglavlje');
        $now = new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb'));
        self::add($header,'datumVrijemeSlanja',$now->format('Y-m-d\TH:i:s').'.'.substr($now->format('u'),0,4));
        self::add($header,$report?'vrstaRacuna':'vrstaERacuna',$report?'IR':$direction);
        foreach ($documents as $xml) {
            if (!is_string($xml)) {
                throw new RuntimeException('Očekuje se UBL XML dokument.');
            }
            $this->validator->validate($xml);
            $this->map($xml,self::add($root,$report?'Racun':'ERacun'),$copy);
            if (strlen($doc->saveXML()) > 4*1024*1024) {
                throw new RuntimeException('F2 paket prekoračuje lokalno ograničenje veličine.');
            }
        }
        return F2SoapClient::prepare($doc->saveXML(),$key,$certificate);
    }

    private function map(string $xml,DOMElement $out,bool $copy): void
    {
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype !== null) {
            throw new RuntimeException('Neispravan UBL.');
        }
        $root=$doc->documentElement;
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xp->registerNamespace('ext','urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
        $xp->registerNamespace('hrextac','urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1');
        $type=$root->localName;
        // O must not be coerced into a taxable domestic profile or inferred from legal IDs.
        if ($xp->query('//cac:TaxCategory[normalize-space(cbc:ID)="O"] | //cac:ClassifiedTaxCategory[normalize-space(cbc:ID)="O"]')->length!==0) {
            throw new RuntimeException('O/HR:O je UBL-only profil; F2 identifikacija stranaka još nije verificirana.');
        }
        if ($xp->query('//cac:TaxCategory[normalize-space(cbc:ID)="K" or normalize-space(cbc:ID)="G"] | //cac:ClassifiedTaxCategory[normalize-space(cbc:ID)="K" or normalize-space(cbc:ID)="G"]')->length!==0) {
            throw new RuntimeException('K/G je UBL-only profil; F2 identifikacija stranih stranaka još nije verificirana.');
        }
        $issueDate=self::value($xp,$root,'cbc:IssueDate');
        $report=$out->namespaceURI===self::REPORT_NS;
        if (!in_array($type,['Invoice','CreditNote'],true)
            || self::value($xp,$root,'cbc:'.$type.'TypeCode') !== ($type==='Invoice'?'380':'381')
            || self::value($xp,$root,'cbc:DocumentCurrencyCode') !== 'EUR'
            || $xp->query('//cbc:PrepaidAmount | //cbc:PayableRoundingAmount | //cbc:TaxCurrencyCode')->length !== 0) {
            throw new RuntimeException('UBL sadrži nepodržanu poreznu ili novčanu konstrukciju.');
        }
        self::fields($xp,$root,$out,['brojDokumenta'=>'cbc:ID','datumIzdavanja'=>'cbc:IssueDate','vrstaDokumenta'=>'cbc:'.$type.'TypeCode',($report?'valutaRacuna':'valutaERacuna')=>'cbc:DocumentCurrencyCode']);
        self::optional($xp,$root,$out,'datumDospijecaPlacanja','cbc:DueDate');
        self::fields($xp,$root,$out,['vrstaPoslovnogProcesa'=>'cbc:ProfileID']);
        self::optional($xp,$root,$out,'referencaNaUgovor','cac:ContractDocumentReference/cbc:ID');
        self::optional($xp,$root,$out,'datumIsporuke','cac:Delivery/cbc:ActualDeliveryDate');
        foreach ($xp->query('./cac:BillingReference',$root) as $ref) {
            self::fields($xp,$ref,self::add($out,$report?'PrethodniRacun':'PrethodniERacun'),['brojDokumenta'=>'cac:InvoiceDocumentReference/cbc:ID','datumIzdavanja'=>'cac:InvoiceDocumentReference/cbc:IssueDate']);
        }
        $supplier=self::one($xp,$root,'cac:AccountingSupplierParty');
        $issuer=self::add($out,'Izdavatelj');
        self::party($xp,$supplier,$issuer);
        $operatorOib=self::value($xp,$supplier,'cac:SellerContact/cbc:ID');
        try {
            EuropeanVatIdentity::assertOib($operatorOib);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Neispravan OIB UBL operatera.',0,$e);
        }
        self::add($issuer,'oibOperatera',$operatorOib);
        self::party($xp,self::one($xp,$root,'cac:AccountingCustomerParty'),self::add($out,'Primatelj'));
        foreach ($xp->query('./cac:PaymentMeans',$root) as $payment) {
            if (self::value($xp,$payment,'cbc:PaymentMeansCode') !== '30') {
                throw new RuntimeException('Nepodržan način plaćanja u ovom profilu.');
            }
            $account=self::one($xp,$payment,'cac:PayeeFinancialAccount');
            $target=self::add($out,'PrijenosSredstava');
            self::fields($xp,$account,$target,['identifikatorRacunaZaPlacanje'=>'cbc:ID']);
            self::optional($xp,$account,$target,'nazivRacunaZaPlacanje','cbc:Name');
            self::optional($xp,$account,$target,'identifikatorPruzateljaPlatnihUsluga','cac:FinancialInstitutionBranch/cbc:ID');
        }
        $total=self::one($xp,$root,'cac:LegalMonetaryTotal');
        $tax=self::one($xp,$root,'cac:TaxTotal');
        $target=self::add($out,'DokumentUkupanIznos');
        $net=self::money($xp,$total,$target,'neto','cbc:LineExtensionAmount');
        $allowances=$xp->query('./cbc:AllowanceTotalAmount',$total)->length===0?0:self::money($xp,$total,$target,'popust','cbc:AllowanceTotalAmount');
        $charges=$xp->query('./cbc:ChargeTotalAmount',$total)->length===0?0:self::money($xp,$total,$target,'trosak','cbc:ChargeTotalAmount');
        $exclusive=self::money($xp,$total,$target,'iznosBezPdv','cbc:TaxExclusiveAmount');
        $vat=self::money($xp,$tax,$target,'pdv','cbc:TaxAmount');
        $gross=self::money($xp,$total,$target,'iznosSPdv','cbc:TaxInclusiveAmount');
        $payable=self::money($xp,$total,$target,'iznosKojiDospijevaZaPlacanje','cbc:PayableAmount');
        try {
            $expectedExclusive=HrVatAmounts::adjustedBase($net,$allowances,$charges);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Nedosljedni ukupni iznosi.',0,$e);
        }
        if ($exclusive!==$expectedExclusive || $gross!==$exclusive+$vat || $payable!==$gross) {
            throw new RuntimeException('Nedosljedni ukupni iznosi.');
        }
        $groups=[];
        $profiles=[];
        $sumTax=0;
        foreach ($xp->query('./cac:TaxSubtotal',$tax) as $sub) {
            $cat=self::one($xp,$sub,'cac:TaxCategory');
            $profile=self::taxProfile($xp,$cat);
            [$rate,$category,$hrCode,$code,$reason]=$profile;
            $group=$category.':'.$rate;
            if (isset($groups[$group])) {
                throw new RuntimeException('Duplicirana porezna skupina.');
            }
            $target=self::add($out,'RaspodjelaPdv');
            self::add($target,'kategorijaPdv',$category);
            $base=self::money($xp,$sub,$target,'oporeziviIznos','cbc:TaxableAmount');
            $amount=self::money($xp,$sub,$target,'iznosPoreza','cbc:TaxAmount');
            self::add($target,'stopa',(string)$rate);
            if ($code!==null) {
                self::add($target,'razlogOslobodenja',$code);
                self::add($target,'tekstRazlogaOslobodenja',$reason);
            }
            self::add($target,'hrOznakaKategorijaPdv',$hrCode);
            if ($amount!==HrVatAmounts::vatCents($base,$rate)) {
                throw new RuntimeException('Nedosljedan PDV skupine.');
            }
            $groups[$group]=$base;
            $profiles[$group]=$profile;
            $sumTax+=$amount;
        }
        self::verifyHrBreakdown($xp,$root,$groups,$profiles,$vat);
        $adjustmentNodes=$xp->query('./cac:AllowanceCharge',$root);
        if ($adjustmentNodes->length>1000) {
            throw new RuntimeException('Previše dokumentnih prilagodbi.');
        }
        $mappedAdjustments=$adjustmentNodes->length;
        $adjustmentBases=[];
        $adjusted=[];
        $mappedAllowances=0;
        $mappedCharges=0;
        // F2 XSD requires all discounts before all charges, irrespective of UBL order.
        foreach ([false,true] as $charge) {
            foreach ($adjustmentNodes as $node) {
                $indicator=self::value($xp,$node,'cbc:ChargeIndicator');
                if (!in_array($indicator,['false','0','true','1'],true)) {
                    throw new RuntimeException('Neispravan indikator troška.');
                }
                if (in_array($indicator,['true','1'],true)!==$charge) {
                    continue;
                }
                $cat=self::one($xp,$node,'cac:TaxCategory');
                $profile=self::taxProfile($xp,$cat);
                [$rate,$category,$hrCode,$taxCode,$taxReason]=$profile;
                $group=$category.':'.$rate;
                if (($profiles[$group]??null)!==$profile
                    || $cat->childElementCount!==($taxCode===null?4:6) || self::one($xp,$cat,'cac:TaxScheme')->childElementCount!==1) {
                    throw new RuntimeException('Nepodržana struktura popusta ili troška.');
                }
                [, $amount,$reason,$code,$base]=self::adjustmentData($xp,$node,$rate,$category,true);
                if ($base!==null) {
                    $adjustmentBases[$group][]=$base;
                }
                $target=self::add($out,$charge?'DokumentTrosak':'DokumentPopust');
                self::money($xp,$node,$target,$charge?'iznosTrosak':'iznosPopust','cbc:Amount');
                $sum=$charge?$mappedCharges:$mappedAllowances;
                if ($amount>HrVatAmounts::MAX_DOCUMENT_CENTS-$sum) {
                    throw new RuntimeException('Zbroj popusta ili troškova prekoračuje profil.');
                }
                $bucket=$charge?'charge':'allowance';
                $adjusted[$group][$bucket]=($adjusted[$group][$bucket]??0)+$amount;
                self::add($target,'kategorijaPdv',$category);
                if ($charge) {
                    self::add($target,'hrOznakaPorezneKategorije',$hrCode);
                    $mappedCharges+=$amount;
                } else {
                    $mappedAllowances+=$amount;
                }
                self::add($target,'stopaPdv',(string)$rate);
                if ($charge && $taxCode!==null) {
                    self::add($target,'tekstRazlogaOslobodenjaPdv',$taxReason);
                    self::add($target,'razlogOslobodenjaPdv',$taxCode);
                }
                if (!$charge) {
                    self::add($target,'tekstRazlogaPopusta',$reason);
                    if ($code!==null) {
                        self::add($target,'razlogPopusta',$code);
                    }
                }
                // The original UBL retains the commercial charge reason; F2 has no corresponding field.
            }
        }
        if ($mappedAllowances!==$allowances || $mappedCharges!==$charges) {
            throw new RuntimeException('Zbroj popusta ili troškova ne odgovara dokumentu.');
        }
        $lines=[];
        $mappedBaseQuantities=0;
        foreach ($xp->query('./cac:'.$type.'Line',$root) as $line) {
            $target=self::add($out,$report?'StavkaRacuna':'StavkaERacuna');
            $quantity=self::one($xp,$line,'cbc:'.($type==='Invoice'?'InvoicedQuantity':'CreditedQuantity'));
            try {
                $milli=HrVatAmounts::quantityMilli(trim($quantity->textContent));
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException('Količina izvan podržanog profila.',0,$e);
            }
            self::add($target,'kolicina',HrVatAmounts::quantityText($milli));
            self::add($target,'jedinicaMjere',$quantity->getAttribute('unitCode'));
            $lineNet=self::money($xp,$line,$target,'neto','cbc:LineExtensionAmount');
            $price=self::money($xp,$line,$target,'artiklNetoCijena','cac:Price/cbc:PriceAmount');
            $baseMilli=1000;
            $baseNodes=$xp->query('./cac:Price/cbc:BaseQuantity',$line);
            try {
                if ($baseNodes->length!==0) {
                    $mappedBaseQuantities++;
                    $base=self::one($xp,$line,'cac:Price/cbc:BaseQuantity');
                    $baseMilli=HrVatAmounts::quantityMilli(self::value($xp,$line,'cac:Price/cbc:BaseQuantity'));
                    self::add($target,'artiklOsnovnaKolicina',HrVatAmounts::quantityText($baseMilli));
                    if ($base->hasAttribute('unitCode')) {
                        $unit=$base->getAttribute('unitCode');
                        if ($unit==='' || $unit!==$quantity->getAttribute('unitCode')) {
                            throw new RuntimeException('Jedinica osnovne količine ne odgovara jedinici stavke.');
                        }
                        self::add($target,'artiklJedinicaMjereZaOsnovnuKolicinu',$unit);
                    }
                }
                $expected=HrVatAmounts::lineCents($milli,$price,$baseMilli);
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException('Cijena ili osnovna količina izvan podržanog profila.',0,$e);
            }
            $item=self::one($xp,$line,'cac:Item');
            $profile=self::taxProfile($xp,self::one($xp,$item,'cac:ClassifiedTaxCategory'));
            [$rate,$category,$hrCode]=$profile;
            $group=$category.':'.$rate;
            if (($profiles[$group]??null)!==$profile) {
                throw new RuntimeException('Porezna oznaka ili razlog stavke ne odgovara poreznoj skupini.');
            }
            $lineNodes=$xp->query('./cac:AllowanceCharge',$line);
            if ($lineNodes->length>100) {
                throw new RuntimeException('Previše prilagodbi stavke.');
            }
            $mappedAdjustments+=$lineNodes->length;
            $lineAllowance=0;
            $lineCharge=0;
            foreach ($lineNodes as $node) {
                [$charge,$amount,,,$base]=self::adjustmentData($xp,$node,$rate,$category,false);
                if ($base!==null && $base!==$expected) {
                    throw new RuntimeException('Postotna osnovica ne odgovara početnom neto iznosu stavke.');
                }
                $sum=$charge?$lineCharge:$lineAllowance;
                if ($amount>HrVatAmounts::MAX_DOCUMENT_CENTS-$sum) {
                    throw new RuntimeException('Zbroj prilagodbi stavke prekoračuje profil.');
                }
                if ($charge) {
                    $lineCharge+=$amount;
                } else {
                    $lineAllowance+=$amount;
                }
            }
            try {
                $expected=HrVatAmounts::adjustedBase($expected,$lineAllowance,$lineCharge);
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException('Neispravna prilagođena cijena stavke.',0,$e);
            }
            if ($lineNet!==$expected) {
                throw new RuntimeException('Nedosljedna cijena stavke.');
            }
            self::add($target,'artiklKategorijaPdv',$category);
            self::add($target,'artiklStopaPdv',(string)$rate);
            self::fields($xp,$item,$target,['artiklNaziv'=>'cbc:Name']);
            self::optional($xp,$item,$target,'artiklOpis','cbc:Description');
            self::add($target,'artiklHrOznakaKategorijaPdv',$hrCode);
            $code=self::one($xp,$item,'cac:CommodityClassification/cbc:ItemClassificationCode');
            if ($code->getAttribute('listID')!=='CG') {
                throw new RuntimeException('Očekuje se KPD klasifikacija.');
            }
            $class=self::add($target,'ArtiklIdentifikatorKlasifikacija');
            try {
                $kpd=HrKpd::validate($code->textContent,$issueDate);
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException('Neispravna KPD oznaka za datum izdavanja dokumenta.',0,$e);
            }
            self::add($class,'identifikatorKlasifikacije',$kpd);
            self::add($class,'identifikatorSheme','CG');
            // The final group base may be smaller than its line total due to discounts.
            $prior=$lines[$group]??0;
            if (!isset($groups[$group]) || $lineNet>HrVatAmounts::MAX_DOCUMENT_CENTS-$prior) {
                throw new RuntimeException('Stavke prekoračuju podržani profil skupine.');
            }
            $lines[$group]=$prior+$lineNet;
        }
        if ($xp->query('//cbc:BaseQuantity')->length!==$mappedBaseQuantities) {
            throw new RuntimeException('Nepodržana osnovna količina izvan cijene stavke.');
        }
        if ($xp->query('//cac:AllowanceCharge')->length!==$mappedAdjustments) {
            throw new RuntimeException('Nepodržana prilagodba izvan dokumenta ili stavke.');
        }
        $lineTotal=array_sum($lines);
        foreach ($adjusted as $group=>$entry) {
            if (!isset($lines[$group])) {
                throw new RuntimeException('Popust ili trošak bez pripadajuće skupine stavke.');
            }
            foreach ($adjustmentBases[$group]??[] as $base) {
                if ($base!==$lines[$group]) {
                    throw new RuntimeException('Postotna osnovica ne odgovara početnoj osnovici skupine.');
                }
            }
            try {
                $lines[$group]=HrVatAmounts::adjustedBase($lines[$group],$entry['allowance']??0,$entry['charge']??0);
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException('Neispravna prilagođena porezna osnovica.',0,$e);
            }
        }
        ksort($lines);
        ksort($groups);
        if ($lines!==$groups || $lineTotal!==$net || $sumTax!==$vat) {
            throw new RuntimeException('Stavke i porezne skupine nisu usklađene.');
        }
        self::add($out,'indikatorKopije',$copy?'true':'false');
    }
}
