<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2SoapClient;
use Brendigo\Fiskalizacija\F2XadesSigner;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use PHPUnit\Framework\TestCase;

final class F2SoapClientTest extends TestCase
{
    private function credentials(): array
    {
        $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr = openssl_csr_new(['commonName'=>'Brendigo test'],$key,['digest_alg'=>'sha256']);
        $cert = openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertTrue(openssl_x509_export($cert,$pem));
        return [$key,$pem];
    }

    public function testAuthenticatedResponseReturnsServerIdSeparately(): void
    {
        [$key,$cert] = $this->credentials();
        $ns = 'http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
        $xml = '<f:EvidentirajNaplatuOdgovor xmlns:f="'.$ns.'" f:id="server-response"><f:datumVrijemeSlanja>2026-12-09T12:00:00.0000</f:datumVrijemeSlanja><f:Odgovor><f:idZahtjeva>123e4567-e89b-12d3-a456-426614174000</f:idZahtjeva><f:prihvacenZahtjev>true</f:prihvacenZahtjev></f:Odgovor></f:EvidentirajNaplatuOdgovor>';
        $soap = F2XadesSigner::sign($xml,$key,$cert);
        $client = new F2SoapClient(new FiscalResponsePolicy([$cert]));
        $result = $client->authenticateResponse($soap,['namespace'=>$ns,'response'=>'EvidentirajNaplatuOdgovor','localId'=>'local-request']);
        self::assertTrue($result['accepted']);
        self::assertSame('local-request',$result['localId']);
        self::assertSame('123e4567-e89b-12d3-a456-426614174000',$result['serverRequestId']);
    }

    public function testRepeatedAuthenticatedResponseRejectedAcrossClients(): void
    {
        [$key,$cert]=$this->credentials();
        $ns='http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
        $now=(new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb')))->format('Y-m-d\TH:i:s').'.0000';
        $xml='<f:EvidentirajNaplatuOdgovor xmlns:f="'.$ns.'" f:id="server-response"><f:datumVrijemeSlanja>'.$now.'</f:datumVrijemeSlanja><f:Odgovor><f:idZahtjeva>123e4567-e89b-12d3-a456-426614174000</f:idZahtjeva><f:prihvacenZahtjev>true</f:prihvacenZahtjev></f:Odgovor></f:EvidentirajNaplatuOdgovor>';
        $soap=F2XadesSigner::sign($xml,$key,$cert);
        $path=sys_get_temp_dir().'/brendigo-replay-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            $ctx=['namespace'=>$ns,'response'=>'EvidentirajNaplatuOdgovor','localId'=>'local-1'];
            $first=new F2SoapClient(new FiscalResponsePolicy([$cert]),'EDUC',false,new \Brendigo\Fiskalizacija\F2ReplayJournal($path));
            self::assertTrue($first->authenticateResponse($soap,$ctx)['accepted']);
            $second=new F2SoapClient(new FiscalResponsePolicy([$cert]),'EDUC',false,new \Brendigo\Fiskalizacija\F2ReplayJournal($path));
            $ctx['localId']='local-2';
            $this->expectException(RuntimeException::class);
            $second->authenticateResponse($soap,$ctx);
        } finally {
            foreach (glob($path.'/*')?:[] as $entry) {
                rmdir($entry);
            }
            rmdir($path);
        }
    }

    public function testStaleSignedResponseRejectedBeforeJournalClaim(): void
    {
        [$key,$cert]=$this->credentials();
        $ns='http://www.porezna-uprava.gov.hr/fin/2024/types/eIzvjestavanje';
        $old=(new DateTimeImmutable('now',new DateTimeZone('Europe/Zagreb')))->modify('-30 minutes')->format('Y-m-d\TH:i:s').'.0000';
        $xml='<f:EvidentirajNaplatuOdgovor xmlns:f="'.$ns.'" f:id="old-response"><f:datumVrijemeSlanja>'.$old.'</f:datumVrijemeSlanja><f:Odgovor><f:idZahtjeva>123e4567-e89b-12d3-a456-426614174000</f:idZahtjeva><f:prihvacenZahtjev>true</f:prihvacenZahtjev></f:Odgovor></f:EvidentirajNaplatuOdgovor>';
        $soap=F2XadesSigner::sign($xml,$key,$cert);
        $path=sys_get_temp_dir().'/brendigo-replay-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            $client=new F2SoapClient(new FiscalResponsePolicy([$cert]),'EDUC',false,new \Brendigo\Fiskalizacija\F2ReplayJournal($path));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('vremenskog prozora');
            $client->authenticateResponse($soap,['namespace'=>$ns,'response'=>'EvidentirajNaplatuOdgovor','localId'=>'local-1']);
        } finally {
            rmdir($path);
        }
    }

    public function testTransportWithoutJournalFailsBeforeNetwork(): void
    {
        [$key,$cert]=$this->credentials();
        $soap=\Brendigo\Fiskalizacija\F2ReportingBuilder::authorizations(null,'auth-1',$key,$cert);
        $client=new F2SoapClient(new FiscalResponsePolicy([$cert]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('trajni F2 dnevnik');
        $client->sendPrepared($soap,$cert);
    }

    public function testMissingRevocationPolicyFailsBeforeJournalReservation(): void
    {
        [$key,$cert]=$this->credentials();
        $soap=\Brendigo\Fiskalizacija\F2ReportingBuilder::authorizations(null,'auth-1',$key,$cert);
        $path=sys_get_temp_dir().'/brendigo-revocation-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            $journal=new \Brendigo\Fiskalizacija\F2ReplayJournal($path,random_bytes(32));
            $client=new F2SoapClient(new FiscalResponsePolicy([$cert]),'EDUC',false,$journal);
            try {
                $client->sendPrepared($soap,$cert);
                self::fail('Mrežno slanje mora biti blokirano.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('provjere opoziva CIS',$e->getMessage());
            }
            self::assertSame(['state'=>'not-found'],$journal->recover('EDUC','auth-1'));
        } finally {
            rmdir($path);
        }
    }

    public function testProductionRequiresExplicitOptIn(): void
    {
        [, $cert] = $this->credentials();
        $this->expectException(RuntimeException::class);
        new F2SoapClient(new FiscalResponsePolicy([$cert]),'PROD');
    }

    public function testUnknownOperationRejected(): void
    {
        $this->expectException(RuntimeException::class);
        F2SoapClient::requestContext('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><Unknown xmlns="urn:unknown"/></s:Body></s:Envelope>');
    }
    public function testStaticCrlDoesNotEnableF2Transport(): void
    {
        [$key,$cert]=$this->credentials();
        $soap=\Brendigo\Fiskalizacija\F2ReportingBuilder::authorizations(null,'auth-1',$key,$cert);
        $path=sys_get_temp_dir().'/brendigo-static-crl-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            // Syntax-valid PEM configuration only; the gate must reject before PKI or network execution.
            $dummy="-----BEGIN X509 CRL-----\nAA==\n-----END X509 CRL-----\n";
            $static=new \Brendigo\Fiskalizacija\CertificateRevocationPolicy('/usr/bin/openssl',$cert,$dummy);
            $journal=new \Brendigo\Fiskalizacija\F2ReplayJournal($path,random_bytes(32));
            $client=new F2SoapClient(new FiscalResponsePolicy([$cert],$static),'EDUC',false,$journal,$static);
            try {
                $client->sendPrepared($soap,$cert);
                self::fail('Statična CRL politika nije dovoljna.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('OCSP/CRL',$e->getMessage());
            }
            self::assertSame(['state'=>'not-found'],$journal->recover('EDUC','auth-1'));
        } finally {
            rmdir($path);
        }
    }
    public function testMissingTlsPolicyBlocksBeforePkiAndJournal(): void
    {
        [$key,$cert]=$this->credentials();
        $soap=\Brendigo\Fiskalizacija\F2ReportingBuilder::authorizations(null,'tls-gate',$key,$cert);
        $path=sys_get_temp_dir().'/brendigo-tls-gate-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            // Valid object shape, but no network or disk read is permitted before the TLS gate.
            $live=(new ReflectionClass(\Brendigo\Fiskalizacija\LivePkiPolicy::class))->newInstanceWithoutConstructor();
            $journal=new \Brendigo\Fiskalizacija\F2ReplayJournal($path,random_bytes(32));
            $client=new F2SoapClient(new FiscalResponsePolicy([$cert],null,$live),'EDUC',false,$journal,null,$live);
            try {
                $client->sendPrepared($soap,$cert);
                self::fail('TLS politika mora biti obvezna.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('TLS politika opoziva',$e->getMessage());
            }
            self::assertSame(['state'=>'not-found'],$journal->recover('EDUC','tls-gate'));
        } finally {
            rmdir($path);
        }
    }
}
