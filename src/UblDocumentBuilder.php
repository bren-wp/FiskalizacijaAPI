<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/** Domaći EUR račun ili odobrenje, PDV kategorije S/Z/E/AE, cijene u centima. */
final class UblDocumentBuilder
{
    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const EXT = 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2';
    private const HR = 'urn:mfin.gov.hr:schema:xsd:HRExtensionAggregateComponents-1';
    private const CUSTOMIZATION = 'urn:cen.eu:en16931:2017#compliant#urn:mfin.gov.hr:cius-2025:1.0#conformant#urn:mfin.gov.hr:ext-2025:1.0';

    public function __construct(private HrSchematronValidator $validator) {}

    /** @param array $data Dokument, stranke i stavke prema dokumentiranom ograničenom profilu. */
    public function buildInvoice(array $data): string
    {
        return $this->build($data, false);
    }

    public function buildCreditNote(array $data): string
    {
        return $this->build($data, true);
    }

    private static function string(array $data, string $key): string
    {
        $v = $data[$key] ?? null;
        if (!is_string($v) || trim($v) === '' || strlen($v) > 1024) {
            throw new InvalidArgumentException('Neispravno ili nedostaje polje: '.$key);
        }
        return $v;
    }

    private static function integer(array $data, string $key, int $min, int $max): int
    {
        $v = $data[$key] ?? null;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new InvalidArgumentException('Neispravno cjelobrojno polje: '.$key);
        }
        return $v;
    }

    private static function add(DOMElement $parent, string $prefix, string $name, ?string $value = null, array $attributes = []): DOMElement
    {
        $doc = $parent->ownerDocument;
        $el = $doc->createElementNS(match ($prefix) {'cbc'=>self::CBC,'cac'=>self::CAC,'ext'=>self::EXT,'hrextac'=>self::HR}, $prefix.':'.$name);
        if ($value !== null) {
            $el->appendChild($doc->createTextNode($value));
        }
        foreach ($attributes as $key => $val) {
            $el->setAttribute($key, $val);
        }
        return $parent->appendChild($el);
    }

    private static function amount(DOMElement $parent, string $name, int $cents): void
    {
        self::add($parent, 'cbc', $name, intdiv($cents, 100).'.'.str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT), ['currencyID'=>'EUR']);
    }

    private static function party(DOMElement $root, string $type, array $data,bool $outOfScope=false): DOMElement
    {
        $parent = self::add($root, 'cac', $type);
        $party = self::add($parent, 'cac', 'Party');
        $oib = self::string($data, 'oib');
        if (!preg_match('/^[0-9]{11}$/D', $oib)) {
            throw new InvalidArgumentException('OIB mora imati 11 znamenki.');
        }
        self::add($party, 'cbc', 'EndpointID', $oib, ['schemeID'=>'9934']);
        if ($outOfScope) {
            // The official special-case seller identification uses EndpointID or PartyIdentification.
            self::add(self::add($party,'cac','PartyIdentification'),'cbc','ID',$oib,['schemeID'=>'9934']);
        }
        $address = self::add($party, 'cac', 'PostalAddress');
        self::add($address, 'cbc', 'StreetName', self::string($data, 'street'));
        self::add($address, 'cbc', 'CityName', self::string($data, 'city'));
        self::add($address, 'cbc', 'PostalZone', self::string($data, 'postalCode'));
        self::add(self::add($address, 'cac', 'Country'), 'cbc', 'IdentificationCode', 'HR');
        if (!$outOfScope) {
            $tax = self::add($party, 'cac', 'PartyTaxScheme');
            self::add($tax, 'cbc', 'CompanyID', 'HR'.$oib);
            self::add(self::add($tax, 'cac', 'TaxScheme'), 'cbc', 'ID', 'VAT');
        }
        $legal=self::add($party,'cac','PartyLegalEntity');
        self::add($legal,'cbc','RegistrationName',self::string($data,'name'));
        if ($outOfScope) {
            self::add($legal,'cbc','CompanyID',$oib);
        }
        return $parent;
    }

    /** Limited foreign buyer identity; GLN is separate from VAT registration. */
    private static function foreignCustomer(DOMElement $root,array $data,string $profile): void
    {
        $country=$profile==='K'?'SI':'CH';
        if (($data['country']??null)!==$country || array_key_exists('oib',$data)
            || ($data['endpointScheme']??null)!=='0088') {
            throw new InvalidArgumentException('Neispravna država ili shema identifikacije stranog kupca.');
        }
        $gln=self::string($data,'endpointId');
        if (!preg_match('/^[0-9]{13}$/D',$gln)) {
            throw new InvalidArgumentException('GLN mora sadržavati 13 znamenki.');
        }
        $sum=0;
        for ($i=0;$i<12;$i++) {
            $sum+=(int)$gln[$i]*($i%2===0?1:3);
        }
        if ((10-$sum%10)%10!==(int)$gln[12]) {
            throw new InvalidArgumentException('Neispravna kontrolna znamenka GLN-a.');
        }
        $vat=$data['vatId']??null;
        if ($profile==='K') {
            if (!is_string($vat) || !preg_match('/^SI[1-9][0-9]{7}$/D',$vat)) {
                throw new InvalidArgumentException('K profil zahtijeva slovenski PDV identifikator.');
            }
            $sum=0;
            for ($i=0;$i<7;$i++) {
                $sum+=(int)$vat[$i+2]*(8-$i);
            }
            if ((11-$sum%11)%10!==(int)$vat[9] || $vat[9]==='0') {
                throw new InvalidArgumentException('Neispravna kontrolna znamenka SI PDV identifikatora.');
            }
        } elseif (array_key_exists('vatId',$data)) {
            throw new InvalidArgumentException('Ograničeni G profil ne prihvaća PDV identifikator kupca.');
        }
        $party=self::add(self::add($root,'cac','AccountingCustomerParty'),'cac','Party');
        self::add($party,'cbc','EndpointID',$gln,['schemeID'=>'0088']);
        $address=self::add($party,'cac','PostalAddress');
        self::add($address,'cbc','StreetName',self::string($data,'street'));
        self::add($address,'cbc','CityName',self::string($data,'city'));
        self::add($address,'cbc','PostalZone',self::string($data,'postalCode'));
        self::add(self::add($address,'cac','Country'),'cbc','IdentificationCode',$country);
        if ($vat!==null) {
            $tax=self::add($party,'cac','PartyTaxScheme');
            self::add($tax,'cbc','CompanyID',$vat);
            self::add(self::add($tax,'cac','TaxScheme'),'cbc','ID','VAT');
        }
        self::add(self::add($party,'cac','PartyLegalEntity'),'cbc','RegistrationName',self::string($data,'name'));
    }

    private static function category(DOMElement $parent, string $name, int $rate,string $category,?string $code,?string $reason): void
    {
        $prefix = $name === 'HRTaxCategory' ? 'hrextac' : 'cac';
        $cat = self::add($parent, $prefix, $name);
        [$category,$hrCode]=in_array($category,['O','K','G'],true)?[$category,'HR:'.$category]:HrVatAmounts::category($rate,$category);
        self::add($cat, 'cbc', 'ID', $category);
        self::add($cat, 'cbc', 'Name', $hrCode);
        if ($category!=='O') {
            self::add($cat, 'cbc', 'Percent', (string)$rate);
        }
        if ($code!==null) {
            self::add($cat,'cbc','TaxExemptionReasonCode',$code);
            self::add($cat,'cbc','TaxExemptionReason',$reason);
        }
        self::add(self::add($cat, $prefix, $prefix === 'hrextac' ? 'HRTaxScheme' : 'TaxScheme'), 'cbc', 'ID', 'VAT');
    }

    /** Check percentage metadata against the unadjusted line or group base. */
    private static function percentage(array $entry,int $base,int $amount): ?int
    {
        if (!array_key_exists('percent',$entry) && !array_key_exists('baseCents',$entry)) {
            return null;
        }
        $points=HrVatAmounts::percentageBasisPoints($entry['percent']??null);
        if (($entry['baseCents']??null)!==$base || HrVatAmounts::percentageCents($base,$points)!==$amount) {
            throw new InvalidArgumentException('Postotak, osnovica i iznos popusta ili troška nisu usklađeni.');
        }
        return $points;
    }

    private static function adjustmentNode(DOMElement $parent,array $entry,int $base,?int $points): DOMElement
    {
        $node=self::add($parent,'cac','AllowanceCharge');
        self::add($node,'cbc','ChargeIndicator',$entry['charge']?'true':'false');
        if (isset($entry['reasonCode'])) {
            self::add($node,'cbc','AllowanceChargeReasonCode',$entry['reasonCode']);
        }
        self::add($node,'cbc','AllowanceChargeReason',$entry['reason']);
        if ($points!==null) {
            self::add($node,'cbc','MultiplierFactorNumeric',HrVatAmounts::percentageText($points));
        }
        self::amount($node,'Amount',$entry['amountCents']);
        if ($points!==null) {
            self::amount($node,'BaseAmount',$base);
        }
        return $node;
    }

    private function build(array $data, bool $credit): string
    {
        if (PHP_INT_SIZE < 8) {
            throw new InvalidArgumentException('Za izračun iznosa potreban je 64-bitni PHP.');
        }
        $lines = $data['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines) || count($lines) < 1 || count($lines) > 1000) {
            throw new InvalidArgumentException('Potrebno je od jedne do 1000 stavki.');
        }
        $outOfScope=array_key_exists('outOfScope',$data)?$data['outOfScope']:false;
        if (!is_bool($outOfScope)) {
            throw new InvalidArgumentException('outOfScope mora biti logička vrijednost.');
        }
        $crossBorder=array_key_exists('crossBorder',$data)?$data['crossBorder']:null;
        if (array_key_exists('crossBorder',$data) && (!in_array($crossBorder,['K','G'],true) || $outOfScope)) {
            throw new InvalidArgumentException('Neispravan zasebni prekogranični profil.');
        }
        if ($crossBorder!==null && (array_key_exists('adjustments',$data) && $data['adjustments']!==[])) {
            throw new InvalidArgumentException('Prekogranične prilagodbe još nisu podržane.');
        }
        if ($crossBorder===null && (array_key_exists('deliveryCountry',$data) || array_key_exists('deliveryDate',$data)
            || (is_array($data['customer']??null) && array_intersect(['country','vatId','endpointId','endpointScheme'],array_keys($data['customer']))!==[]))) {
            throw new InvalidArgumentException('Strani identitet zahtijeva izričit prekogranični profil.');
        }
        if (is_array($data['supplier']??null) && array_key_exists('country',$data['supplier']) && $data['supplier']['country']!=='HR') {
            throw new InvalidArgumentException('Podržan je samo hrvatski izdavatelj.');
        }
        foreach ($lines as $line) {
            if (!is_array($line) || (($line['vatCategory']??'S')==='O')!==$outOfScope) {
                throw new InvalidArgumentException('Kategorija O zahtijeva zaseban izričito odabran dokument bez drugih kategorija.');
            }
            if ($crossBorder!==null && (($line['vatCategory']??null)!==$crossBorder || ($line['vatRate']??null)!==0
                || (array_key_exists('adjustments',$line) && $line['adjustments']!==[]))) {
                throw new InvalidArgumentException('Prekogranični dokument zahtijeva jedinstvenu K/G kategoriju bez prilagodbi.');
            }
            if ($outOfScope && array_key_exists('vatRate',$line)) {
                throw new InvalidArgumentException('O profil nema stopu PDV-a.');
            }
        }
        $type = $credit ? 'CreditNote' : 'Invoice';
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->appendChild($doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:'.$type.'-2', $type));
        self::add($root, 'cbc', 'CustomizationID', self::CUSTOMIZATION);
        self::add($root, 'cbc', 'ProfileID', self::string($data, 'profile'));
        self::add($root, 'cbc', 'ID', self::string($data, 'id'));
        self::add($root, 'cbc', 'IssueDate', self::string($data, 'issueDate'));
        self::add($root, 'cbc', 'IssueTime', self::string($data, 'issueTime'));
        if (!$credit) {
            self::add($root, 'cbc', 'DueDate', self::string($data, 'dueDate'));
        }
        self::add($root, 'cbc', $type.'TypeCode', $credit ? '381' : '380');
        self::add($root, 'cbc', 'DocumentCurrencyCode', 'EUR');
        if ($credit) {
            $ref = self::add(self::add($root, 'cac', 'BillingReference'), 'cac', 'InvoiceDocumentReference');
            self::add($ref, 'cbc', 'ID', self::string($data, 'originalId'));
            self::add($ref, 'cbc', 'IssueDate', self::string($data, 'originalDate'));
        }
        $supplier = self::party($root, 'AccountingSupplierParty', $data['supplier'],$outOfScope);
        $seller = self::add($supplier, 'cac', 'SellerContact');
        self::add($seller, 'cbc', 'ID', self::string($data, 'operatorOib'));
        self::add($seller, 'cbc', 'Name', self::string($data, 'operatorName'));
        if ($crossBorder===null) {
            self::party($root, 'AccountingCustomerParty', $data['customer'],$outOfScope);
        } else {
            self::foreignCustomer($root,$data['customer'],$crossBorder);
            $country=$crossBorder==='K'?'SI':'CH';
            $date=self::string($data,'deliveryDate');
            if (($data['deliveryCountry']??null)!==$country || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$date,$parts)
                || !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) {
                throw new InvalidArgumentException('Neispravan datum ili država prekogranične isporuke.');
            }
            $delivery=self::add($root,'cac','Delivery');
            self::add($delivery,'cbc','ActualDeliveryDate',$date);
            $address=self::add(self::add($delivery,'cac','DeliveryLocation'),'cac','Address');
            self::add(self::add($address,'cac','Country'),'cbc','IdentificationCode',$country);
        }
        if (!$credit) {
            $payment = self::add($root, 'cac', 'PaymentMeans');
            self::add($payment, 'cbc', 'PaymentMeansCode', '30');
            self::add(self::add($payment, 'cac', 'PayeeFinancialAccount'), 'cbc', 'ID', self::string($data, 'iban'));
        }
        $groups = [];
        $net = 0;
        $calculated = [];
        foreach ($lines as $line) {
            $quantity = HrVatAmounts::quantityMilli($line['quantity']??null);
            if ($quantity>100000000) {
                throw new InvalidArgumentException('Količina stavke prekoračuje 100000.');
            }
            $price = self::integer($line, 'unitPriceCents', 1, 100000000);
            $rate = $outOfScope?0:self::integer($line, 'vatRate', 0, 25);
            $declared=array_key_exists('vatCategory',$line)?$line['vatCategory']:'S';
            if (!is_string($declared)) {
                throw new InvalidArgumentException('Porezna kategorija mora biti izričita oznaka.');
            }
            [$category]=$outOfScope?['O']:($crossBorder!==null?[$crossBorder]:HrVatAmounts::category($rate,$declared));
            if (in_array($category,['S','Z'],true) && (array_key_exists('vatExemptionReason',$line) || array_key_exists('vatExemptionReasonCode',$line))) {
                throw new InvalidArgumentException('Kategorija S/Z ne smije sadržavati razlog oslobođenja.');
            }
            [$code,$reason]=$outOfScope
                ?HrVatAmounts::outOfScope($line['vatExemptionReasonCode']??null,$line['vatExemptionReason']??null)
                :($crossBorder!==null
                    ?HrVatAmounts::crossBorder($category,$rate,$line['vatExemptionReasonCode']??null,$line['vatExemptionReason']??null)
                    :HrVatAmounts::exemption($category,$line['vatExemptionReasonCode']??null,$line['vatExemptionReason']??null));
            $group=$category.':'.$rate;
            $meta=[$rate,$category,$code,$reason];
            if (isset($groups[$group]) && $groups[$group]['meta']!==$meta) {
                throw new InvalidArgumentException('Razlozi oslobođenja unutar porezne skupine moraju biti jednaki.');
            }
            $baseMilli=array_key_exists('priceBaseQuantity',$line)?HrVatAmounts::quantityMilli($line['priceBaseQuantity']):1000;
            if (array_key_exists('priceBaseUnitCode',$line)
                && (!array_key_exists('priceBaseQuantity',$line) || $line['priceBaseUnitCode']!==self::string($line,'unitCode'))) {
                throw new InvalidArgumentException('Jedinica osnovne količine mora odgovarati jedinici stavke.');
            }
            $initial=HrVatAmounts::lineCents($quantity,$price,$baseMilli);
            $lineAdjustments=array_key_exists('adjustments',$line)?$line['adjustments']:[];
            if (!is_array($lineAdjustments) || !array_is_list($lineAdjustments) || count($lineAdjustments)>100) {
                throw new InvalidArgumentException('Neispravna lista prilagodbi stavke.');
            }
            $lineAllowance=0;
            $lineCharge=0;
            $lineEntries=[];
            foreach ($lineAdjustments as $entry) {
                if (!is_array($entry) || array_diff(array_keys($entry),['charge','amountCents','reason','reasonCode','percent','baseCents'])!==[]
                    || !is_bool($entry['charge']??null)) {
                    throw new InvalidArgumentException('Neispravna prilagodba stavke.');
                }
                $amount=self::integer($entry,'amountCents',1,HrVatAmounts::MAX_DOCUMENT_CENTS);
                HrVatAmounts::adjustment($amount,$rate,$category,$entry['charge'],$entry['reason']??null,$entry['reasonCode']??null,$outOfScope);
                $points=self::percentage($entry,$initial,$amount);
                $sum=$entry['charge']?$lineCharge:$lineAllowance;
                if ($amount>HrVatAmounts::MAX_DOCUMENT_CENTS-$sum) {
                    throw new InvalidArgumentException('Zbroj prilagodbi stavke prekoračuje profil.');
                }
                if ($entry['charge']) {
                    $lineCharge+=$amount;
                } else {
                    $lineAllowance+=$amount;
                }
                $lineEntries[]=[$entry,$points];
            }
            $total=HrVatAmounts::adjustedBase($initial,$lineAllowance,$lineCharge);
            if ($total>HrVatAmounts::MAX_DOCUMENT_CENTS-$net) {
                throw new InvalidArgumentException('Neto iznos dokumenta prekoračuje podržani profil.');
            }
            $net += $total;
            $groups[$group]=['meta'=>$meta,'base'=>($groups[$group]['base']??0)+$total];
            $calculated[] = [$line,$quantity,$price,$rate,$total,$category,$code,$reason,$baseMilli,$initial,$lineEntries];
        }
        $adjustments=array_key_exists('adjustments',$data)?$data['adjustments']:[];
        if (!is_array($adjustments) || !array_is_list($adjustments) || count($adjustments)>1000) {
            throw new InvalidArgumentException('Neispravna lista popusta i troškova.');
        }
        $allowances=0;
        $charges=0;
        $adjusted=[];
        foreach ($adjustments as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry),['charge','amountCents','vatRate','vatCategory','reason','reasonCode','percent','baseCents'])!==[]
                || !is_bool($entry['charge']??null) || !is_string($entry['vatCategory']??null)) {
                throw new InvalidArgumentException('Neispravna struktura popusta ili troška.');
            }
            $charge=$entry['charge'];
            $amount=self::integer($entry,'amountCents',1,HrVatAmounts::MAX_DOCUMENT_CENTS);
            if ($outOfScope && array_key_exists('vatRate',$entry)) {
                throw new InvalidArgumentException('Dokumentna O prilagodba nema stopu PDV-a.');
            }
            $rate=$outOfScope?0:self::integer($entry,'vatRate',0,25);
            $category=$entry['vatCategory'];
            HrVatAmounts::adjustment($amount,$rate,$category,$charge,$entry['reason']??null,$entry['reasonCode']??null,$outOfScope);
            $group=$category.':'.$rate;
            if (!isset($groups[$group])) {
                throw new InvalidArgumentException('Popust ili trošak zahtijeva postojeću poreznu skupinu stavke.');
            }
            $bucket=$charge?'charge':'allowance';
            $prior=$adjusted[$group][$bucket]??0;
            $sum=$charge?$charges:$allowances;
            if ($amount>HrVatAmounts::MAX_DOCUMENT_CENTS-$sum) {
                throw new InvalidArgumentException('Zbroj popusta ili troškova prekoračuje profil.');
            }
            $adjusted[$group][$bucket]=$prior+$amount;
            if ($charge) {
                $charges+=$amount;
            } else {
                $allowances+=$amount;
            }
            $points=self::percentage($entry,$groups[$group]['base'],$amount);
            $node=self::adjustmentNode($root,$entry,$groups[$group]['base'],$points);
            self::category($node,'TaxCategory',...$groups[$group]['meta']);
        }
        foreach ($adjusted as $group=>$entry) {
            $groups[$group]['base']=HrVatAmounts::adjustedBase($groups[$group]['base'],$entry['allowance']??0,$entry['charge']??0);
        }
        $exclusive=HrVatAmounts::adjustedBase($net,$allowances,$charges);
        $taxTotal = 0;
        $taxes = [];
        foreach ($groups as $group=>$entry) {
            $taxes[$group]=HrVatAmounts::vatCents($entry['base'],$entry['meta'][0]);
            $taxTotal+=$taxes[$group];
        }
        if ($taxTotal>HrVatAmounts::MAX_DOCUMENT_CENTS-$exclusive) {
            throw new InvalidArgumentException('Bruto iznos dokumenta prekoračuje podržani profil.');
        }
        // HR-BR-26 requires an HR VAT breakdown for exempt supplies.
        // In this bounded profile all groups retain their original category and base.
        if (isset($groups['E:0'])) {
            $extensions = self::add($root, 'ext', 'UBLExtensions');
            $root->insertBefore($extensions, $root->firstChild);
            $content = self::add(self::add($extensions, 'ext', 'UBLExtension'), 'ext', 'ExtensionContent');
            $hrTax = self::add(self::add($content, 'hrextac', 'HRFISK20Data'), 'hrextac', 'HRTaxTotal');
            self::amount($hrTax, 'TaxAmount', $taxTotal);
            foreach ($groups as $group=>$entry) {
                $sub = self::add($hrTax, 'hrextac', 'HRTaxSubtotal');
                self::amount($sub, 'TaxableAmount', $entry['base']);
                self::amount($sub, 'TaxAmount', $taxes[$group]);
                self::category($sub, 'HRTaxCategory', ...$entry['meta']);
            }
        }
        $tax = self::add($root, 'cac', 'TaxTotal');
        self::amount($tax, 'TaxAmount', $taxTotal);
        foreach ($groups as $group=>$entry) {
            $sub = self::add($tax, 'cac', 'TaxSubtotal');
            self::amount($sub, 'TaxableAmount', $entry['base']);
            self::amount($sub, 'TaxAmount', $taxes[$group]);
            self::category($sub,'TaxCategory',...$entry['meta']);
        }
        $monetary = self::add($root, 'cac', 'LegalMonetaryTotal');
        self::amount($monetary, 'LineExtensionAmount', $net);
        self::amount($monetary, 'TaxExclusiveAmount', $exclusive);
        self::amount($monetary, 'TaxInclusiveAmount', $exclusive+$taxTotal);
        if ($allowances>0) {
            self::amount($monetary,'AllowanceTotalAmount',$allowances);
        }
        if ($charges>0) {
            self::amount($monetary,'ChargeTotalAmount',$charges);
        }
        self::amount($monetary, 'PayableAmount', $exclusive+$taxTotal);
        foreach ($calculated as $i=>[$line,$quantity,$price,$rate,$total,$category,$code,$reason,$baseMilli,$initial,$lineEntries]) {
            $node = self::add($root, 'cac', $type.'Line');
            self::add($node, 'cbc', 'ID', (string)($i+1));
            self::add($node, 'cbc', $credit ? 'CreditedQuantity' : 'InvoicedQuantity', HrVatAmounts::quantityText($quantity), ['unitCode'=>self::string($line,'unitCode')]);
            self::amount($node, 'LineExtensionAmount', $total);
            foreach ($lineEntries as [$entry,$points]) {
                self::adjustmentNode($node,$entry,$initial,$points);
            }
            $item = self::add($node, 'cac', 'Item');
            self::add($item, 'cbc', 'Name', self::string($line, 'name'));
            self::add(self::add($item, 'cac', 'CommodityClassification'), 'cbc', 'ItemClassificationCode', self::string($line,'kpd'), ['listID'=>'CG']);
            self::category($item, 'ClassifiedTaxCategory', $rate,$category,$code,$reason);
            $priceNode=self::add($node,'cac','Price');
            self::amount($priceNode,'PriceAmount',$price);
            if (array_key_exists('priceBaseQuantity',$line)) {
                $attributes=array_key_exists('priceBaseUnitCode',$line)?['unitCode'=>$line['priceBaseUnitCode']]:[];
                self::add($priceNode,'cbc','BaseQuantity',HrVatAmounts::quantityText($baseMilli),$attributes);
            }
        }
        $xml = $doc->saveXML();
        $this->validator->validate($xml);
        return $xml;
    }
}
