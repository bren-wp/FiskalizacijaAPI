<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\AmsDiscovery;
use Brendigo\Fiskalizacija\MpsMetadataVerifier;
use Brendigo\Fiskalizacija\MpsClient;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use PHPUnit\Framework\TestCase;

final class MpsMetadataTest extends TestCase
{
    private function fixture(?string $endpointPem=null): array
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'Brendigo test MPS'],$key,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        $der=preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/','',$pem);
        $endpointDer=$endpointPem===null?$der:preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/','',$endpointPem);
        $xml='<SignedServiceMetadata xmlns="http://docs.oasis-open.org/bdxr/ns/SMP/2016/05"><ServiceMetadata><ServiceInformation>'
            .'<ParticipantIdentifier scheme="iso6523-actorid-upis">9934:11111111119</ParticipantIdentifier>'
            .'<DocumentIdentifier scheme="busdox-docid-qns">'.AmsDiscovery::documentIdentifier('Invoice').'</DocumentIdentifier>'
            .'<ProcessList><Process><ProcessIdentifier scheme="cenbii-procid-ubl">urn:fdc:eracun.hr:poacc:en16931:any</ProcessIdentifier>'
            .'<ServiceEndpointList><Endpoint transportProfile="eracun-transport-as4-v1_0"><EndpointURI>https://as4.example.com/services/msh</EndpointURI>'
            .'<RequireBusinessLevelSignature>true</RequireBusinessLevelSignature><Certificate>'.$endpointDer.'</Certificate></Endpoint></ServiceEndpointList></Process></ProcessList>'
            .'<Extension><ExtensionID>eRacunParticipantData</ExtensionID><hr:HRMPS xmlns:hr="http://porezna-uprava.hr/mps/extension"><hr:ParticipantOIB>11111111119</hr:ParticipantOIB><hr:AccessPointOIB>18683136487</hr:AccessPointOIB></hr:HRMPS></Extension>'
            .'</ServiceInformation></ServiceMetadata></SignedServiceMetadata>';
        $doc=new DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        $digest=base64_encode(hash('sha256',$doc->C14N(false,false),true));
        $ds='http://www.w3.org/2000/09/xmldsig#';
        $sigDoc=new DOMDocument();
        self::assertTrue($sigDoc->loadXML('<ds:Signature xmlns:ds="'.$ds.'"><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><ds:Reference URI=""><ds:Transforms><ds:Transform Algorithm="'.$ds.'enveloped-signature"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue>'.$digest.'</ds:DigestValue></ds:Reference></ds:SignedInfo><ds:SignatureValue/><ds:KeyInfo><ds:X509Data><ds:X509Certificate>'.$der.'</ds:X509Certificate></ds:X509Data></ds:KeyInfo></ds:Signature>'));
        $sig=$doc->documentElement->appendChild($doc->importNode($sigDoc->documentElement,true));
        self::assertTrue(openssl_sign($sig->getElementsByTagNameNS($ds,'SignedInfo')->item(0)->C14N(false,false),$bytes,$key,OPENSSL_ALGO_SHA256));
        $sig->getElementsByTagNameNS($ds,'SignatureValue')->item(0)->textContent=base64_encode($bytes);
        return [$doc->saveXML(),new FiscalResponsePolicy([$pem])];
    }

    public function testVerifiedEndpoint(): void
    {
        [$xml,$policy]=$this->fixture();
        $result=MpsMetadataVerifier::verify($xml,'9934','11111111119','Invoice',$policy);
        self::assertSame('https://as4.example.com/services/msh',$result['url']);
        self::assertSame('18683136487',$result['accessPointOib']);
        self::assertTrue($result['requiresBusinessSignature']);
    }

    public function testTamperedEndpointRejected(): void
    {
        [$xml,$policy]=$this->fixture();
        $this->expectException(RuntimeException::class);
        MpsMetadataVerifier::verify(str_replace('as4.example.com','other.example.com',$xml),'9934','11111111119','Invoice',$policy);
    }

    public function testWrongParticipantRejected(): void
    {
        [$xml,$policy]=$this->fixture();
        $this->expectException(RuntimeException::class);
        MpsMetadataVerifier::verify($xml,'9934','18683136487','Invoice',$policy);
    }

    public function testUntrustedSignerRejected(): void
    {
        [$xml]=$this->fixture();
        [, $other]=$this->fixture();
        $this->expectException(RuntimeException::class);
        MpsMetadataVerifier::verify($xml,'9934','11111111119','Invoice',$other);
    }

    public function testUnapprovedCandidateRejectedBeforeNetwork(): void
    {
        [, $policy]=$this->fixture();
        $client=new MpsClient('https://mps.example.com/service','8.8.8.8',$policy);
        $this->expectException(RuntimeException::class);
        $client->fetch('https://other.example.com/service','9934','11111111119');
    }
    public function testAs4CertificateRevocationPolicy(): void
    {
        $dir=sys_get_temp_dir().'/brendigo-as4-'.bin2hex(random_bytes(16));
        mkdir($dir,0700);
        try {
            $proc=proc_open(['/bin/bash',__DIR__.'/fixtures/generate-crl.sh',$dir],
                [0=>['file','/dev/null','r'],1=>['file',$dir.'/out.log','w'],2=>['file',$dir.'/err.log','w']],$pipes);
            self::assertIsResource($proc);
            self::assertSame(0,proc_close($proc),file_get_contents($dir.'/err.log')?:'');
            $as4=new \Brendigo\Fiskalizacija\CertificateRevocationPolicy('/usr/bin/openssl',
                file_get_contents($dir.'/root.pem'),file_get_contents($dir.'/current.crl.pem'));
            $valid=file_get_contents($dir.'/valid.pem');
            [$xml,$signer]=$this->fixture($valid);
            $result=MpsMetadataVerifier::verify($xml,'9934','11111111119','Invoice',$signer,$as4);
            self::assertSame(openssl_x509_fingerprint($valid),openssl_x509_fingerprint($result['certificatePem']));
            [$xml,$signer]=$this->fixture(file_get_contents($dir.'/revoked.pem'));
            $this->expectException(RuntimeException::class);
            MpsMetadataVerifier::verify($xml,'9934','11111111119','Invoice',$signer,$as4);
        } finally {
            $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
            }
            rmdir($dir);
        }
    }

    public function testMissingAs4PolicyBlocksLiveFetch(): void
    {
        [, $signer]=$this->fixture();
        $client=new MpsClient('https://mps.example.com/service','8.8.8.8',$signer);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AS4 politika');
        $client->fetch('https://mps.example.com/service','9934','11111111119');
    }
    public function testMissingTlsPolicyBlocksMpsBeforeNetwork(): void
    {
        [, $signer]=$this->fixture();
        $as4=(new ReflectionClass(\Brendigo\Fiskalizacija\CertificateRevocationPolicy::class))->newInstanceWithoutConstructor();
        $client=new MpsClient('https://mps.example.com/service','8.8.8.8',$signer,$as4);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TLS politika opoziva');
        $client->fetch('https://mps.example.com/service','9934','11111111119');
    }
}
