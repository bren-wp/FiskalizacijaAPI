<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1RequestSigner;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use Brendigo\Fiskalizacija\Generators\BrojRacunaType;
use Brendigo\Fiskalizacija\Generators\PorezType;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunZahtjev;
use Brendigo\Fiskalizacija\Generators\RacunNapojnicaType;
use Brendigo\Fiskalizacija\Generators\NapojnicaZahtjev;
use Brendigo\Fiskalizacija\Generators\NapojnicaType;
use Brendigo\Fiskalizacija\Generators\ZaglavljeType;
use Brendigo\Fiskalizacija\ResponseSignatureVerifier;
use Brendigo\Fiskalizacija\SoapEnvelope;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

final class F1GeneratedModelTest extends TestCase
{
    public function testGeneratedIdentifiersAreSafeForSigning(): void
    {
        $ids=[]; $messages=[];
        for ($i=0;$i<128;$i++) {
            foreach ([new RacunZahtjev(),new NapojnicaZahtjev()] as $request) {
                $id=$request->getId();
                self::assertMatchesRegularExpression('/^req-[0-9a-f]{32}$/D',$id);
                $ids[]=$id;
            }
            $uuid=(new ZaglavljeType())->getIdPoruke();
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$uuid);
            $messages[]=$uuid;
        }
        self::assertCount(256,array_unique($ids));
        self::assertCount(128,array_unique($messages));
    }

    public function testGeneratedInvoiceAndTipMatchV110AndSign(): void
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertNotFalse($key);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        self::assertNotFalse($csr);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        self::assertNotFalse($cert);
        self::assertTrue(openssl_x509_export($cert,$pem));
        foreach ([[new RacunZahtjev(),new RacunType(),'11111111119'],
            [new NapojnicaZahtjev(),new RacunNapojnicaType(),null],
            [new NapojnicaZahtjev(),new RacunNapojnicaType(),'11111111119']] as [$request,$bill,$recipient]) {
            $bill->setOib('11111111119');
            $bill->setUSustPdv(true);
            $bill->setDatVrijeme('09.12.2026T12:00:00');
            $bill->setOznSlijed('P');
            $bill->setBrRac(new BrojRacunaType('1','TEST','1'));
            $bill->setPdv([new PorezType('25.00','100.00','25.00')]);
            $bill->setIznosUkupno('125.00');
            $bill->setNacinPlac('G');
            $bill->setOibOper('11111111119');
            $bill->setNakDost(false);
            $bill->generirajZastKod($key,$bill->getOib(),$bill->getDatVrijeme(),'1','TEST','1',$bill->getIznosUkupno());
            $bill->setOibPrimateljaRacuna($recipient);
            if ($bill instanceof RacunNapojnicaType) {
                $bill->setNapojnica(new NapojnicaType('2.00','T'));
            }
            $header=new ZaglavljeType();
            $request->setZaglavlje($header);
            $request->setRacun($bill);
            $xml=(new XMLSerializer($request))->toXml();
            if ($bill instanceof RacunNapojnicaType) {
                $unsigned=new DOMDocument();
                self::assertTrue($unsigned->loadXML($xml,LIBXML_NONET));
                $xp=new DOMXPath($unsigned);
                $xp->registerNamespace('f','http://www.apis-it.hr/fin/2012/types/f73');
                $elements=[];
                foreach ($xp->query('/f:NapojnicaZahtjev/f:Racun/*') as $element) {
                    $elements[]=$element->localName;
                }
                self::assertSame($recipient===null?['Napojnica']:['OibPrimateljaRacuna','Napojnica'],
                    array_values(array_intersect($elements,['OibPrimateljaRacuna','Napojnica'])));
            }
            F1ContractValidator::validateSoap(SoapEnvelope::wrap($xml)->saveXML());
            $soap=F1RequestSigner::sign($xml,$key,$pem);
            F1ContractValidator::validateSoap($soap);
            $doc=new DOMDocument();
            self::assertTrue($doc->loadXML($soap,LIBXML_NONET));
            $root=$doc->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/','Body')->item(0)->firstElementChild;
            ResponseSignatureVerifier::verify($root,$pem);
            self::assertSame($request->getId(),$root->getAttribute('Id'));
            self::assertSame($header->getIdPoruke(),FiscalResponsePolicy::requestContext($soap)['id']);
            $nodes=$root->getElementsByTagNameNS($root->namespaceURI,'OibPrimateljaRacuna');
            self::assertSame($recipient===null?0:1,$nodes->length);
            if ($recipient!==null) {
                self::assertSame($recipient,$nodes->item(0)->textContent);
            }
            if ($bill instanceof RacunNapojnicaType) {
                self::assertSame('2.00',$root->getElementsByTagNameNS($root->namespaceURI,'iznosNapojnice')->item(0)->textContent);
            }
        }
    }

    public function testInvalidRecipientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RacunNapojnicaType())->setOibPrimateljaRacuna('11111111111');
    }
}
