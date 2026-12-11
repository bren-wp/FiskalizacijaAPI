<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** Classification of the VATEX codes pinned in both Croatian F2 XSD contracts. */
final class HrVatex
{
    // Category is constrained only where explicitly supported by the selected profile
    // or the published Peppol code list; null does not authorize any category.
    private const CODES=[
        'VATEX-EU-132'=>['article-132','E',true],
        'VATEX-EU-132-1A'=>['article-132','E',true],
        'VATEX-EU-132-1B'=>['article-132','E',true],
        'VATEX-EU-132-1C'=>['article-132','E',true],
        'VATEX-EU-132-1D'=>['article-132','E',true],
        'VATEX-EU-132-1E'=>['article-132','E',true],
        'VATEX-EU-132-1F'=>['article-132','E',true],
        'VATEX-EU-132-1G'=>['article-132','E',true],
        'VATEX-EU-132-1H'=>['article-132','E',true],
        'VATEX-EU-132-1I'=>['article-132','E',true],
        'VATEX-EU-132-1J'=>['article-132','E',true],
        'VATEX-EU-132-1K'=>['article-132','E',true],
        'VATEX-EU-132-1L'=>['article-132','E',true],
        'VATEX-EU-132-1M'=>['article-132','E',true],
        'VATEX-EU-132-1N'=>['article-132','E',true],
        'VATEX-EU-132-1O'=>['article-132','E',true],
        'VATEX-EU-132-1P'=>['article-132','E',true],
        'VATEX-EU-132-1Q'=>['article-132','E',true],
        'VATEX-EU-143'=>['article-143',null,false],
        'VATEX-EU-143-1A'=>['article-143',null,false],
        'VATEX-EU-143-1B'=>['article-143',null,false],
        'VATEX-EU-143-1C'=>['article-143',null,false],
        'VATEX-EU-143-1D'=>['article-143',null,false],
        'VATEX-EU-143-1E'=>['article-143',null,false],
        'VATEX-EU-143-1F'=>['article-143',null,false],
        'VATEX-EU-143-1FA'=>['article-143',null,false],
        'VATEX-EU-143-1G'=>['article-143',null,false],
        'VATEX-EU-143-1H'=>['article-143',null,false],
        'VATEX-EU-143-1I'=>['article-143',null,false],
        'VATEX-EU-143-1J'=>['article-143',null,false],
        'VATEX-EU-143-1K'=>['article-143',null,false],
        'VATEX-EU-143-1L'=>['article-143',null,false],
        'VATEX-EU-148'=>['article-148',null,false],
        'VATEX-EU-148-A'=>['article-148',null,false],
        'VATEX-EU-148-B'=>['article-148',null,false],
        'VATEX-EU-148-C'=>['article-148',null,false],
        'VATEX-EU-148-D'=>['article-148',null,false],
        'VATEX-EU-148-E'=>['article-148',null,false],
        'VATEX-EU-148-F'=>['article-148',null,false],
        'VATEX-EU-148-G'=>['article-148',null,false],
        'VATEX-EU-151'=>['article-151',null,false],
        'VATEX-EU-151-1A'=>['article-151',null,false],
        'VATEX-EU-151-1AA'=>['article-151',null,false],
        'VATEX-EU-151-1B'=>['article-151',null,false],
        'VATEX-EU-151-1C'=>['article-151',null,false],
        'VATEX-EU-151-1D'=>['article-151',null,false],
        'VATEX-EU-151-1E'=>['article-151',null,false],
        'VATEX-EU-309'=>['article-309',null,false],
        'VATEX-EU-79-C'=>['article-79-c',null,false],
        'VATEX-EU-AE'=>['reverse-charge','AE',true],
        'VATEX-EU-D'=>['special-scheme','E',false],
        'VATEX-EU-F'=>['special-scheme','E',false],
        'VATEX-EU-G'=>['export','G',false],
        'VATEX-EU-I'=>['special-scheme','E',false],
        'VATEX-EU-IC'=>['intra-community-supply','K',false],
        'VATEX-EU-J'=>['special-scheme','E',false],
        'VATEX-EU-O'=>['out-of-scope','O',false],
        'VATEX-FR-CNWVAT'=>['foreign-national',null,false],
        'VATEX-FR-FRANCHISE'=>['foreign-national',null,false],
    ];

    /** @return array{code:string,family:string,category:?string,supportedDomestic:bool} */
    public static function classify(string $code): array
    {
        $entry=self::CODES[$code]??null;
        if ($entry===null) {
            throw new InvalidArgumentException('Nepoznata ili nepodržana VATEX šifra.');
        }
        return ['code'=>$code,'family'=>$entry[0],'category'=>$entry[1],'supportedDomestic'=>$entry[2]];
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    public static function assertDomestic(string $category,string $code): void
    {
        $profile=self::classify($code);
        if (!$profile['supportedDomestic'] || $profile['category']!==$category) {
            throw new InvalidArgumentException('VATEX šifra nije dopuštena u ovom domaćem poreznom profilu.');
        }
    }
}
