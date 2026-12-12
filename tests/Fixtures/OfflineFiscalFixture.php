<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\Generators\BrojRacunaType;
use Brendigo\Fiskalizacija\Generators\PorezType;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunNapojnicaType;
use PHPUnit\Framework\Assert;

/** Exclusively synthetic keys, invoices and responses; never used for EDUC or PROD. */
final class OfflineFiscalFixture
{
    public const NS='http://www.apis-it.hr/fin/2012/types/f73';
    public const JIR='12345678-1234-1234-1234-123456789abc';

    public static function credentials(): array
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        Assert::assertNotFalse($key);
        $csr=openssl_csr_new(['commonName'=>'Brendigo offline test'],$key,['digest_alg'=>'sha256']);
        Assert::assertNotFalse($csr);
        $cert=openssl_csr_sign($csr,null,$key,1,['digest_alg'=>'sha256']);
        Assert::assertNotFalse($cert);
        Assert::assertTrue(openssl_x509_export($cert,$pem));
        return [$key,$pem];
    }

    public static function fill(RacunType|RacunNapojnicaType $bill, OpenSSLAsymmetricKey $key): void
    {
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
    }

    public static function response(string $kind,string $id,OpenSSLAsymmetricKey $key): string
    {
        Assert::assertContains($kind,['RacunOdgovor','NapojnicaOdgovor']);
        Assert::assertMatchesRegularExpression('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$id);
        $content=$kind==='RacunOdgovor'
            ? '<f:Jir>'.self::JIR.'</f:Jir>'
            : '<f:PorukaOdgovora><f:SifraPoruke>p002</f:SifraPoruke><f:Poruka>Uspješna dostava podataka o napojnici.</f:Poruka></f:PorukaOdgovora>';
        $doc=new DOMDocument();
        Assert::assertTrue($doc->loadXML('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:f="'.self::NS.'"><s:Body><f:'.$kind.' Id="offline-response"><f:Zaglavlje><f:IdPoruke>'.$id.'</f:IdPoruke><f:DatumVrijeme>09.12.2026T12:00:00</f:DatumVrijeme></f:Zaglavlje>'.$content.'</f:'.$kind.'></s:Body></s:Envelope>',LIBXML_NONET));
        $body=$doc->getElementsByTagNameNS(self::NS,$kind)->item(0);
        $digest=base64_encode(hash('sha256',$body->C14N(true),true));
        $signature=new DOMDocument();
        Assert::assertTrue($signature->loadXML('<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><ds:Reference URI="#offline-response"><ds:Transforms><ds:Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><ds:Transform Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue>'.$digest.'</ds:DigestValue></ds:Reference></ds:SignedInfo><ds:SignatureValue/></ds:Signature>',LIBXML_NONET));
        $sig=$body->appendChild($doc->importNode($signature->documentElement,true));
        Assert::assertTrue(openssl_sign($sig->firstElementChild->C14N(true),$signed,$key,OPENSSL_ALGO_SHA256));
        $sig->lastElementChild->textContent=base64_encode($signed);
        return $doc->saveXML();
    }
}
