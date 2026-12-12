<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\QRGenerator;
use PHPUnit\Framework\TestCase;

final class QRGeneratorTest extends TestCase
{
    private const JIR='12345678-1234-1234-1234-123456789012';
    private const ZKI='12345678123412341234123456789012';

    public function testOfficialPayloadExamplesAndEuroCents(): void
    {
        foreach ([[self::JIR,'21.09.2020T06:30:00','1525.99','jir','20200921_0630','152599'],
            [self::JIR,'10.01.2021T14:00:00','-105.50','jir','20210110_1400','-10550'],
            [self::ZKI,'05.02.2021T08:01:00','5.10','zki','20210205_0801','510'],
            [self::ZKI,'01.01.2027 19:00:59','47','zki','20270101_1900','4700'],
            [self::JIR,'29.02.2028T00:00:00','0.01','jir','20280229_0000','1'],
            [self::JIR,'12.12.2026T12:00:00','-0.00','jir','20261212_1200','0'],
            [self::JIR,'12.12.2026T12:00:00','99999999.99','jir','20261212_1200','9999999999'],
            [self::JIR,'12.12.2026T12:00:00','-9999999.99','jir','20261212_1200','-999999999']] as [$id,$date,$amount,$parameter,$stamp,$cents]) {
            self::assertSame('https://porezna.gov.hr/rn?'.$parameter.'='.$id.'&datv='.$stamp.'&izn='.$cents,
                (new QRGenerator($id,$date,$amount))->generateUrl());
        }
    }

    public function testInvalidPayloadsFailClosed(): void
    {
        $date='12.12.2026T12:00:00';
        foreach ([['bad',$date,'1.00'],[self::JIR.'&foo=1',$date,'1.00'],[self::JIR,'29.02.2026T12:00:00','1.00'],
            [self::JIR,'12.12.2026T24:00:00','1.00'],[self::JIR,$date,1.25],[self::JIR,$date,'1,25'],
            [self::JIR,$date,'100000000.00'],[self::JIR,$date,'-10000000.00'],[self::JIR,$date,'0.001']] as [$id,$stamp,$amount]) {
            try {
                new QRGenerator($id,$stamp,$amount);
                self::fail('Neispravan QR podatak mora biti odbijen.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('',$e->getMessage());
            }
        }
    }

    public function testQrCodeIsPngWithProportionalWhiteMargin(): void
    {
        foreach ([self::JIR,self::ZKI] as $id) {
            $data=(new QRGenerator($id,'12.12.2026T20:00:00','456.10'))->getQrCode();
            self::assertStringStartsWith('data:image/png;base64,',$data);
            $png=base64_decode(substr($data,strlen('data:image/png;base64,')),true);
            self::assertNotFalse($png);
            $image=imagecreatefromstring($png);
            self::assertNotFalse($image);
            self::assertSame(imagesx($image),imagesy($image));
            self::assertGreaterThanOrEqual(300,imagesx($image));
            self::assertTrue(imageistruecolor($image));
            $size=imagesx($image);
            $blackPixels=0;
            $unexpectedPixels=0;
            $nonWhiteMarginPixels=0;
            // Check every pixel, including all four full 30 px quiet-zone bands.
            for ($y=0;$y<$size;$y++) {
                for ($x=0;$x<$size;$x++) {
                    $pixel=imagecolorat($image,$x,$y);
                    if ($pixel===0x000000) {
                        $blackPixels++;
                    } elseif ($pixel!==0xffffff) {
                        $unexpectedPixels++;
                    }
                    if (($x<30 || $y<30 || $x>=$size-30 || $y>=$size-30) && $pixel!==0xffffff) {
                        $nonWhiteMarginPixels++;
                    }
                }
            }
            self::assertSame(0,$unexpectedPixels,'QR PNG mora sadržavati samo neprozirnu crnu i bijelu.');
            self::assertSame(0,$nonWhiteMarginPixels,'Cijeli zaštitni rub QR koda mora biti bijel.');
            self::assertGreaterThan(0,$blackPixels,'QR PNG mora sadržavati crne module.');
        }
    }
}
