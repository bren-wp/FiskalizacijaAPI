<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use DateTimeImmutable;
use DateTimeZone;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use InvalidArgumentException;

/** F1 technical specification v2.7, section 2.7. No network request is performed. */
class QRGenerator
{
    private string $url;

    /** Accepts a JIR or, when no JIR is available, the original ZKI. */
    public function __construct($jir, $date, $amount)
    {
        if (!is_string($jir)) {
            throw new InvalidArgumentException('JIR ili ZKI mora biti tekst.');
        }
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$jir)===1) {
            $parameter='jir';
        } elseif (preg_match('/\A[0-9a-f]{32}\z/D',$jir)===1) {
            $parameter='zki';
        } else {
            throw new InvalidArgumentException('Neispravan JIR ili ZKI.');
        }
        if (!is_string($date) || preg_match('/\A[0-9]{2}\.[0-9]{2}\.[0-9]{4}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$date)!==1) {
            throw new InvalidArgumentException('Neispravan datum i vrijeme računa.');
        }
        $date=str_replace('T',' ',$date);
        $parsed=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$date,new DateTimeZone('UTC'));
        if ($parsed===false || $parsed->format('d.m.Y H:i:s')!==$date || substr($date,6,4)==='0000') {
            throw new InvalidArgumentException('Neispravan datum i vrijeme računa.');
        }
        $decimal=F1Decimal::amount($amount);
        $negative=str_starts_with($decimal,'-');
        $cents=ltrim(str_replace('.','',ltrim($decimal,'-')),'0');
        $cents=$cents===''?'0':$cents;
        if ($negative) {
            $cents='-'.$cents;
        }
        if (strlen($cents)>10) {
            throw new InvalidArgumentException('Iznos QR koda prekoračuje 10 znakova s predznakom.');
        }
        $this->url='https://porezna.gov.hr/rn?'.$parameter.'='.$jir.'&datv='.$parsed->format('Ymd_Hi').'&izn='.$cents;
    }

    public function generateUrl(): string
    {
        return $this->url;
    }

    public function getQrCode(): string
    {
        // Model 2, smallest version for ECC L; 30 px margin around a 240 px symbol.
        // Printing at >= 20 mm symbol width with proportional margin is the caller's duty.
        $qrCode=new QrCode($this->url,new Encoding('UTF-8'),ErrorCorrectionLevel::Low,240,30);
        // Endroid 6 defaults to GD palette quantization, which can alter even pure white.
        // Endroid 5 already writes truecolor PNG and ignores this writer option.
        return (new PngWriter())->write($qrCode, null, null, ['number_of_colors' => null])->getDataUri();
    }
}
