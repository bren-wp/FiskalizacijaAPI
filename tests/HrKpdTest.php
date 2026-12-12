<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\HrKpd;
use PHPUnit\Framework\TestCase;

final class HrKpdTest extends TestCase
{
    public function testAllOfficialLeafCodeTransitions(): void
    {
        $changes=HrKpd::changes();
        self::assertSame('2027-01-01',$changes['effectiveDate']);
        self::assertCount(12,$changes['added']);
        self::assertCount(17,$changes['removed']);
        self::assertSame([],array_intersect($changes['added'],$changes['removed']));
        foreach ($changes['added'] as $code) {
            self::assertSame($code,HrKpd::validate($code,'2027-01-01'));
            $this->assertRejected($code,'2026-12-31');
        }
        foreach ($changes['removed'] as $code) {
            self::assertSame($code,HrKpd::validate($code,'2026-12-31'));
            $this->assertRejected($code,'2027-01-01');
        }
        self::assertSame('01.11.11',HrKpd::validate('01.11.11','2026-12-31'));
        self::assertSame('01.11.11',HrKpd::validate('01.11.11','2027-01-01'));
    }

    public function testInvalidFormatAndDate(): void
    {
        foreach (['01.11','01.11.1','011111','01.11.111',' 01.11.11','01.11.11 ', "01.11.11\n",'０１.11.11',11111,null] as $code) {
            $this->assertRejected($code,'2027-01-01');
        }
        foreach (['2027-02-29','2027-1-01','2027-01-01Z','0000-01-01',null] as $date) {
            $this->assertRejected('01.11.11',$date);
        }
        self::assertSame('01.11.11',HrKpd::validate('01.11.11','2028-02-29'));
    }

    private function assertRejected(mixed $code,mixed $date): void
    {
        try {
            HrKpd::validate($code,$date);
            self::fail('Neispravan KPD mora biti odbijen.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('KPD',$e->getMessage());
        }
    }
}
