<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** AMS BDXL discovery; DNS results are candidates, not authenticated AS4 endpoints. */
final class AmsDiscovery
{
    private const SCHEME = 'iso6523-actorid-upis';

    public static function participant(string $scheme,string $identifier): string
    {
        if (($scheme==='9934' && !preg_match('/^[0-9]{11}$/D',$identifier))
            || ($scheme==='0088' && !preg_match('/^[0-9]{13}$/D',$identifier))
            || !in_array($scheme,['9934','0088'],true)) {
            throw new RuntimeException('Nepodržan AMS identifikator.');
        }
        // Format only: registration and ownership are not established by this check.
        return $scheme.':'.$identifier;
    }

    private static function base32(string $bytes): string
    {
        $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer=0;
        $bits=0;
        $result='';
        foreach (str_split($bytes) as $byte) {
            $buffer=($buffer<<8)|ord($byte);
            $bits+=8;
            while ($bits>=5) {
                $bits-=5;
                $result.=$alphabet[($buffer>>$bits)&31];
            }
            $buffer&=(1<<$bits)-1;
        }
        if ($bits!==0) {
            $result.=$alphabet[($buffer<<(5-$bits))&31];
        }
        return $result;
    }

    public static function dnsName(string $scheme,string $identifier,string $environment='EDUC'): string
    {
        $zone=match($environment) {
            'EDUC'=>'demo',
            'PROD'=>'prod',
            default=>throw new RuntimeException('Nepoznato AMS okruženje.'),
        };
        return strtolower(self::base32(hash('sha256',self::participant($scheme,$identifier),true)))
            .'.'.self::SCHEME.'.'.$zone.'.ams.porezna-uprava.hr.';
    }

    /** Uses the configured system resolver. Empty results do not prove non-registration. */
    public static function discover(string $scheme,string $identifier,string $environment='EDUC'): string
    {
        $name=self::dnsName($scheme,$identifier,$environment);
        $records=@dns_get_record($name,DNS_NAPTR);
        if ($records===false) {
            throw new RuntimeException('AMS DNS upit nije uspio.');
        }
        return self::selectCandidate($records,$name);
    }

    /** Accept only the fixed URI profile, never execute a DNS-supplied regular expression. */
    public static function selectCandidate(array $records,string $expectedName): string
    {
        if (count($records)>64) {
            throw new RuntimeException('Previše AMS zapisa.');
        }
        $urls=[];
        foreach ($records as $record) {
            if (($record['type']??null)!=='NAPTR'
                || strtolower(rtrim((string)($record['host']??''),'.'))!==strtolower(rtrim($expectedName,'.'))
                || strtoupper((string)($record['flags']??''))!=='U'
                || !in_array(strtoupper((string)($record['services']??'')),['ERACUN','ERACUN:META'],true)) {
                continue;
            }
            if (!in_array($record['replacement']??null,['.',''],true)
                || !preg_match('~^!\^\.\*\$!([^!\s]+)!$~D',(string)($record['regex']??''),$m)) {
                throw new RuntimeException('Nepodržan AMS NAPTR izraz.');
            }
            self::assertBase($m[1]);
            $urls[$m[1]]=true;
        }
        if (count($urls)!==1) {
            throw new RuntimeException('AMS nije vratio jednoznačnog kandidata za MPS; status registracije nije potvrđen.');
        }
        return array_key_first($urls);
    }

    public static function assertBase(string $url): void
    {
        $p=parse_url($url);
        if (strlen($url)>2048 || preg_match('/[\x00-\x20\x7f\\\\]/',$url)
            || $p===false || ($p['scheme']??'')!=='https'
            || !isset($p['host']) || !filter_var($p['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !str_contains($p['host'],'.') || filter_var($p['host'],FILTER_VALIDATE_IP)
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !preg_match('~^(?:/[A-Za-z0-9_-]+)*/?$~D',$p['path']??'')) {
            throw new RuntimeException('Neispravna HTTPS adresa MPS kandidata.');
        }
    }

    public static function documentIdentifier(string $document): string
    {
        if (!in_array($document,['Invoice','CreditNote'],true)) {
            throw new RuntimeException('Nepodržan MPS tip dokumenta.');
        }
        return 'urn:oasis:names:specification:ubl:schema:xsd:'.$document.'-2::'.$document
            .'##urn:cen.eu:en16931:2017#compliant#urn:mfin.gov.hr:cius-2025:1.0#conformant#urn:mfin.gov.hr:ext-2025:1.0::2.1';
    }

    public static function metadataUrl(string $base,string $scheme,string $identifier,string $document='Invoice'): string
    {
        self::assertBase($base);
        $participant=self::SCHEME.'::'.self::participant($scheme,$identifier);
        return rtrim($base,'/').'/'.rawurlencode($participant).'/services/'.rawurlencode('busdox-docid-qns::'.self::documentIdentifier($document));
    }
}
