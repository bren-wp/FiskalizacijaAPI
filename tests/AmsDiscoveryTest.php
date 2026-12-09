<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\AmsDiscovery;
use PHPUnit\Framework\TestCase;

final class AmsDiscoveryTest extends TestCase
{
    public function testOfficialHashVectorAndEnvironment(): void
    {
        $prefix='yktnekuybobtefs3pxs5gbbgk24grlivhxrz52ayvi7pi34siagq.iso6523-actorid-upis.';
        self::assertSame($prefix.'demo.ams.porezna-uprava.hr.',AmsDiscovery::dnsName('9934','18683136487'));
        self::assertSame($prefix.'prod.ams.porezna-uprava.hr.',AmsDiscovery::dnsName('9934','18683136487','PROD'));
    }

    private function record(): array
    {
        return ['host'=>AmsDiscovery::dnsName('9934','18683136487'),'type'=>'NAPTR','flags'=>'U',
            'services'=>'ERACUN:meta','regex'=>'!^.*$!https://gateway.apis-it.hr/eRacunSMP!','replacement'=>'.'];
    }

    public function testFixedNaptrCandidateAndEncodedMetadataUrl(): void
    {
        $record=$this->record();
        $base=AmsDiscovery::selectCandidate([$record],$record['host']);
        self::assertSame('https://gateway.apis-it.hr/eRacunSMP',$base);
        $url=AmsDiscovery::metadataUrl($base,'9934','18683136487');
        self::assertStringContainsString('/iso6523-actorid-upis%3A%3A9934%3A18683136487/services/',$url);
        self::assertStringContainsString('%23%23urn%3Acen.eu%3Aen16931%3A2017%23compliant',$url);
        self::assertNull(parse_url($url,PHP_URL_FRAGMENT));
    }

    public function testDynamicRegexRejected(): void
    {
        $record=$this->record();
        $record['regex']='!^(.*)$!https://gateway.apis-it.hr/$1!';
        $this->expectException(RuntimeException::class);
        AmsDiscovery::selectCandidate([$record],$record['host']);
    }

    public function testAmbiguousCandidatesRejected(): void
    {
        $record=$this->record();
        $other=$record;
        $other['regex']='!^.*$!https://other.example/mps!';
        $this->expectException(RuntimeException::class);
        AmsDiscovery::selectCandidate([$record,$other],$record['host']);
    }

    public function testUnsafeUriRejected(): void
    {
        $this->expectException(RuntimeException::class);
        AmsDiscovery::metadataUrl('https://gateway.apis-it.hr@127.0.0.1/mps','9934','18683136487');
    }

    public function testEmptyDnsDoesNotMeanUnregistered(): void
    {
        $this->expectException(RuntimeException::class);
        AmsDiscovery::selectCandidate([],AmsDiscovery::dnsName('9934','18683136487'));
    }
}
