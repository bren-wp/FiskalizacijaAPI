<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1Zki;
use Brendigo\Fiskalizacija\Generators\RacunType;
use Brendigo\Fiskalizacija\Generators\RacunNapojnicaType;
use PHPUnit\Framework\TestCase;

final class F1ZkiTest extends TestCase
{
    public function testCanonicalBytesAndBothExistingModels(): void
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertNotFalse($key);
        $bytes='11111111119'.'12.12.2026 01:02:03'.'42'.'P1'.'2'.'123.40';
        self::assertTrue(openssl_sign($bytes,$signature,$key,OPENSSL_ALGO_SHA1));
        $expected=md5($signature);
        $args=[$key,'11111111119','12.12.2026T01:02:03',42,'P1',2,'123.4'];
        self::assertSame($expected,F1Zki::generate(...$args));
        foreach ([new RacunType(),new RacunNapojnicaType()] as $model) {
            self::assertSame($expected,$model->generirajZastKod(...$args));
            self::assertSame($expected,$model->getZastKod());
        }
        self::assertTrue(openssl_sign($bytes,$old,$key,OPENSSL_ALGO_SHA1));
        self::assertSame(md5($old),F1Zki::reconstructHistoricalSha1(...$args));
        self::assertSame(md5($old),$expected);
        $args[2]='01.01.2027T00:00:00';
        self::assertTrue(openssl_sign('11111111119'.'01.01.2027 00:00:00'.'42'.'P1'.'2'.'123.40',$new,$key,OPENSSL_ALGO_SHA256));
        self::assertSame(md5($new),F1Zki::generate(...$args));
        $args[2]='31.12.2026T23:59:59';
        self::assertTrue(openssl_sign('11111111119'.'31.12.2026 23:59:59'.'42'.'P1'.'2'.'123.40',$last,$key,OPENSSL_ALGO_SHA1));
        self::assertSame(md5($last),F1Zki::generate(...$args));
    }

    public function testNegativeAmountAndUtf8AreSignedExactly(): void
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_sign('11111111119'.'29.02.2028 12:00:00'.'1'.'Č1'.'1'.'-10.00',$signature,$key,OPENSSL_ALGO_SHA256));
        self::assertSame(md5($signature),F1Zki::generate($key,'11111111119','29.02.2028 12:00:00',1,'Č1',1,-10));
    }

    public function testRejectsInvalidInputs(): void
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        self::assertNotFalse($key);
        $valid=[$key,'11111111119','12.12.2026T01:02:03',42,'P1',2,'123.40'];
        foreach ([[1,'11111111111'],[2,'29.02.2026T01:02:03'],[2,'12.12.2026T25:02:03'],[4,"P\0"],[6,1.25],[6,'1,25'],[6,'1.234']] as [$index,$value]) {
            $args=$valid;
            $args[$index]=$value;
            try {
                F1Zki::generate(...$args);
                self::fail('Neispravan ulaz mora biti odbijen.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('',$exception->getMessage());
            }
        }
    }
}
