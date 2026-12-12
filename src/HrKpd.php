<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;

/** KPD format and six-digit additions/deletions under NN 119/2026, decision 1423. */
final class HrKpd
{
    public const EFFECTIVE_DATE='2027-01-01';

    private const ADDED=[
        '06.10.10','16.11.30','16.12.10','16.12.99','46.18.29','46.21.19',
        '58.29.50','60.20.10','63.10.21','63.10.22','64.99.05','68.32.09',
    ];

    private const REMOVED=[
        '01.27.09','06.10.11','06.10.12','16.11.31','16.11.32','16.11.33',
        '16.12.00','42.99.23','60.20.11','60.20.12','60.20.13','63.10.20',
        '63.10.31','63.10.32','66.12.04','66.19.14','68.32.04',
    ];

    private const SOURCE_SHA256='9ea60aedc68eb46be421f277df7462780d16d1528e7f9a9bdd9ef2ac9123a41a';
    private const SOURCE_COUNT=3359;
    private static ?array $baseCodes=null;

    /** Extract only the pinned HR-BR-CL-2 membership expression, never execute external XPath. */
    public static function baselineLiteral(string $expression): string
    {
        if (preg_match_all("~contains\\(' ((?:[0-9]{2}\\.[0-9]{2}\\.[0-9]{2} )+)'\\s*, concat~",$expression,$matches)!==1) {
            throw new RuntimeException('Nepodržan službeni KPD izraz.');
        }
        $literal=' '.$matches[1][0];
        $codes=explode(' ',trim($literal));
        if (count($codes)!==self::SOURCE_COUNT || count(array_unique($codes))!==self::SOURCE_COUNT
            || array_diff(self::REMOVED,$codes)!==[] || array_intersect(self::ADDED,$codes)!==[]) {
            throw new RuntimeException('Službeni KPD katalog ne odgovara očekivanoj osnovici.');
        }
        return $literal;
    }

    private static function baseline(): array
    {
        if (self::$baseCodes!==null) {
            return self::$baseCodes;
        }
        $path=dirname(__DIR__).'/resources/f2/contracts/hr-cius/codelist/HR-CIUS-EXT-EN16931-UBL-codes.sch';
        $bytes=file_get_contents($path);
        if ($bytes===false || !hash_equals(self::SOURCE_SHA256,hash('sha256',$bytes))) {
            throw new RuntimeException('Integritet službenog KPD kataloga nije potvrđen.');
        }
        $doc=new DOMDocument();
        if (!$doc->loadXML($bytes,LIBXML_NONET) || $doc->doctype!==null) {
            throw new RuntimeException('Neispravan službeni KPD katalog.');
        }
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('sch','http://purl.oclc.org/dsdl/schematron');
        $nodes=$xp->query('/sch:pattern/sch:rule/sch:assert[@id="HR-BR-CL-2"]');
        if ($nodes->length!==1) {
            throw new RuntimeException('Nedostaje jedinstveno službeno KPD pravilo.');
        }
        return self::$baseCodes=explode(' ',trim(self::baselineLiteral($nodes->item(0)->getAttribute('test'))));
    }

    private static function assertDate(mixed $issueDate): void
    {
        if (!is_string($issueDate) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D',$issueDate,$date)!==1
            || !checkdate((int)$date[2],(int)$date[3],(int)$date[1])) {
            throw new InvalidArgumentException('Neispravan datum izdavanja za KPD klasifikaciju.');
        }
    }

    /** Sorted six-digit codes from the pinned official validator plus the statutory 2027 delta. */
    public static function codes(string $issueDate): array
    {
        self::assertDate($issueDate);
        $codes=self::baseline();
        if (strcmp($issueDate,self::EFFECTIVE_DATE)>=0) {
            $codes=array_merge(array_diff($codes,self::REMOVED),self::ADDED);
        }
        sort($codes,SORT_STRING);
        return $codes;
    }

    /** Transition delta; names are not part of this membership catalogue. */
    public static function changes(): array
    {
        return ['effectiveDate'=>self::EFFECTIVE_DATE,'added'=>self::ADDED,'removed'=>self::REMOVED];
    }

    /**
     * Validate membership in the dated code catalogue, not the correct classification of the product.
     */
    public static function validate(mixed $code,mixed $issueDate): string
    {
        self::assertDate($issueDate);
        if (!is_string($code) || preg_match('/\A[0-9]{2}\.[0-9]{2}\.[0-9]{2}\z/D',$code)!==1) {
            throw new InvalidArgumentException('KPD oznaka mora imati oblik NN.NN.NN.');
        }
        if (strcmp($issueDate,self::EFFECTIVE_DATE)<0 && in_array($code,self::ADDED,true)) {
            throw new InvalidArgumentException('KPD oznaka primjenjuje se od 1. siječnja 2027.');
        }
        if (strcmp($issueDate,self::EFFECTIVE_DATE)>=0 && in_array($code,self::REMOVED,true)) {
            throw new InvalidArgumentException('KPD oznaka brisana je od 1. siječnja 2027.');
        }
        if (!in_array($code,self::codes($issueDate),true)) {
            throw new InvalidArgumentException('KPD oznaka nije u katalogu za datum izdavanja.');
        }
        return $code;
    }
}
