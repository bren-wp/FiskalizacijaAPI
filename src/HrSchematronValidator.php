<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Izvršava službeni HR CIUS/EXT Schematron preko lokalnog XSLT2 procesora. */
final class HrSchematronValidator
{
    private const COMPILER = [
        'iso_abstract_expand.xsl' => '5018395234799dd65d53a339daaddf445a09dbea',
        'iso_schematron_skeleton_for_saxon.xsl' => 'd18f21626a972d8cde5e010bd92b8b7b9bbd1b14',
        'iso_svrl_for_xslt2.xsl' => '373270d0055b99d21731224b872c46818f209b8e',
    ];
    private const RULES = [
        'HR-CIUS-EXT-EN16931-UBL.sch' => 'ec80647ffab65bb7d0c91f96aaa30fd1f9b50d8b59f1bee96d01cfed54d4bcc2',
        'codelist/HR-CIUS-EXT-EN16931-UBL-codes.sch' => '9ea60aedc68eb46be421f277df7462780d16d1528e7f9a9bdd9ef2ac9123a41a',
    ];
    private string $java;
    private string $jar;

    public function __construct(string $java, string $saxonJar)
    {
        $j = realpath($java);
        $s = realpath($saxonJar);
        if ($j === false || $s === false || !is_file($j) || !is_executable($j) || !is_file($s) || !is_readable($s)) {
            throw new RuntimeException('Nedostaje lokalno konfigurirani Java/Saxon HE runtime.');
        }
        $this->java = $j;
        $this->jar = $s;
    }

    /** @return array<int,array{id:string,flag:string,location:string,message:string}> */
    public function violations(string $xml): array
    {
        F2SchemaValidator::validateUbl($xml);
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) {
            throw new RuntimeException('Neispravan UBL dokument.');
        }
        $base = dirname(__DIR__).'/resources';
        foreach (self::COMPILER as $name => $hash) {
            $bytes = file_get_contents($base.'/schematron/'.$name);
            if ($bytes === false || !hash_equals($hash, sha1('blob '.strlen($bytes)."\0".$bytes))) {
                throw new RuntimeException('Integritet Schematron compilera nije potvrđen.');
            }
        }
        $rules = $base.'/f2/contracts/hr-cius/';
        foreach (self::RULES as $name => $hash) {
            if (!hash_equals($hash, hash_file('sha256', $rules.$name) ?: '')) {
                throw new RuntimeException('Integritet službenih HR pravila nije potvrđen.');
            }
        }
        $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'brendigo-cius-'.bin2hex(random_bytes(16));
        if (!mkdir($temp, 0700)) {
            throw new RuntimeException('Nije moguće pripremiti Schematron validaciju.');
        }
        try {
            $compiler = $base.'/schematron/';
            $this->write($temp.'/input.xml', $doc->saveXML());
            $documentXPath=new DOMXPath($doc);
            $documentXPath->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $issueDates=$documentXPath->query('/*/cbc:IssueDate');
            if ($issueDates->length!==1) {
                throw new RuntimeException('Nedostaje jedinstven datum izdavanja UBL dokumenta.');
            }
            $this->write($temp.'/included.sch', $this->expandOfficialInclude($rules,$issueDates->item(0)->textContent));
            $this->write($temp.'/expanded.sch', $this->transform($temp.'/included.sch', $compiler.'iso_abstract_expand.xsl'));
            $this->write($temp.'/validator.xsl', $this->transform($temp.'/expanded.sch', $compiler.'iso_svrl_for_xslt2.xsl', ['allow-foreign=true', 'phase=#ALL']));
            $svrl = $this->transform($temp.'/input.xml', $temp.'/validator.xsl');
            $report = new DOMDocument();
            if (!$report->loadXML($svrl, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $report->doctype !== null
                || $report->documentElement->namespaceURI !== 'http://purl.oclc.org/dsdl/svrl'
                || $report->documentElement->localName !== 'schematron-output') {
                throw new RuntimeException('Schematron nije vratio valjani SVRL izvještaj.');
            }
            $xp = new DOMXPath($report);
            $xp->registerNamespace('v', 'http://purl.oclc.org/dsdl/svrl');
            if ($xp->query('/v:schematron-output/v:fired-rule')->length === 0) {
                throw new RuntimeException('Nijedno Schematron pravilo nije izvršeno.');
            }
            $result = [];
            foreach ($xp->query('/v:schematron-output/v:failed-assert') as $node) {
                $result[] = ['id' => $node->getAttribute('id'), 'flag' => $node->getAttribute('flag'),
                    'location' => $node->getAttribute('location'), 'message' => trim($xp->evaluate('string(v:text)', $node))];
            }
            return $result;
        } finally {
            foreach (glob($temp.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($temp);
        }
    }

    /** Jedini lokalni include iz točno verificirane verzije HR pravila. */
    private function expandOfficialInclude(string $rules,string $issueDate): string
    {
        $namespace = 'http://purl.oclc.org/dsdl/schematron';
        $main = new DOMDocument();
        $codes = new DOMDocument();
        if (!$main->load($rules.'HR-CIUS-EXT-EN16931-UBL.sch', LIBXML_NONET)
            || !$codes->load($rules.'codelist/HR-CIUS-EXT-EN16931-UBL-codes.sch', LIBXML_NONET)
            || $main->doctype !== null || $codes->doctype !== null
            || $main->documentElement->namespaceURI !== $namespace
            || $main->documentElement->localName !== 'schema'
            || $main->documentElement->getAttribute('queryBinding') !== 'xslt2'
            || $codes->documentElement->namespaceURI !== $namespace
            || $codes->documentElement->localName !== 'pattern'
            || $codes->documentElement->getAttribute('id') !== 'HRCodesmodel') {
            throw new RuntimeException('Neispravni službeni Schematron ugovori.');
        }
        $includes = $main->getElementsByTagNameNS($namespace, 'include');
        if ($includes->length !== 1 || $codes->getElementsByTagNameNS($namespace, 'include')->length !== 0
            || $includes->item(0)->getAttribute('href') !== 'codelist/HR-CIUS-EXT-EN16931-UBL-codes.sch'
            || !$includes->item(0)->parentNode->isSameNode($main->documentElement)) {
            throw new RuntimeException('Nepodržana struktura Schematron includea.');
        }
        // Keep the official source byte-identical. Derive only the dated KPD
        // membership literal in the private, temporary compilation input.
        $xp=new DOMXPath($codes);
        $xp->registerNamespace('sch',$namespace);
        $kpd=$xp->query('/sch:pattern/sch:rule/sch:assert[@id="HR-BR-CL-2"]');
        if ($kpd->length!==1) {
            throw new RuntimeException('Nedostaje jedinstveno službeno KPD pravilo.');
        }
        $assert=$kpd->item(0);
        $expression=$assert->getAttribute('test');
        $literal=HrKpd::baselineLiteral($expression);
        $dated=HrKpd::codes($issueDate);
        if (strcmp($issueDate,HrKpd::EFFECTIVE_DATE)>=0) {
            $expression=str_replace("'".$literal."'","' ".implode(' ',$dated)." '",$expression,$count);
            if ($count!==1) {
                throw new RuntimeException('KPD izraz nije jednoznačno zamijenjen.');
            }
            $assert->setAttribute('test',$expression);
        }
        $include = $includes->item(0);
        $include->parentNode->replaceChild($main->importNode($codes->documentElement, true), $include);
        return $main->saveXML();
    }

    public function validate(string $xml): void
    {
        $violations = $this->violations($xml);
        if ($violations !== []) {
            throw new RuntimeException('HR CIUS/EXT pravila nisu zadovoljena: '.implode(', ', array_unique(array_column($violations, 'id'))));
        }
    }

    private function write(string $path, string $content): void
    {
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new RuntimeException('Privremeni zapis Schematron validacije nije uspio.');
        }
    }

    private function transform(string $input, string $stylesheet, array $parameters = []): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('Lokalni XSLT2 proces nije dostupan.');
        }
        $command = array_merge([$this->java, '-Xmx256m', '-cp', $this->jar, 'net.sf.saxon.Transform',
            '-dtd:off', '-xi:off', '-ext:off', '-s:'.$input, '-xsl:'.$stylesheet], $parameters);
        $proc = proc_open($command, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, null, []);
        if (!is_resource($proc)) {
            throw new RuntimeException('Nije moguće pokrenuti lokalni XSLT2 proces.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = hrtime(true) + 30_000_000_000;
        $exit = -1;
        try {
            do {
                $out .= fread($pipes[1], 65536);
                $err .= fread($pipes[2], 65536);
                if (strlen($out) > 16 * 1024 * 1024 || strlen($err) > 1024 * 1024 || hrtime(true) > $deadline) {
                    proc_terminate($proc, 9);
                    throw new RuntimeException('XSLT2 proces prekoračio je dopuštene resurse.');
                }
                $status = proc_get_status($proc);
                if (!$status['running'] && $status['exitcode'] >= 0) {
                    $exit = $status['exitcode'];
                }
                if ($status['running'] || !feof($pipes[1]) || !feof($pipes[2])) {
                    usleep(10000);
                }
            } while ($status['running'] || !feof($pipes[1]) || !feof($pipes[2]));
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $close = proc_close($proc);
        }
        if (($exit === -1 ? $close : $exit) !== 0 || $out === '') {
            $stage = basename($stylesheet);
            // Compiler stages handle only public, bundled rules, not invoice data.
            $detail = in_array($stage, array_keys(self::COMPILER), true) ? ': '.substr(trim($err), 0, 1200) : '';
            throw new RuntimeException('Izvršavanje XSLT2 nije uspjelo ('.$stage.', izlaz '.($exit === -1 ? $close : $exit).')'.$detail);
        }
        return $out;
    }
}
