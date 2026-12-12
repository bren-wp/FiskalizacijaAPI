<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use InvalidArgumentException;

/** KPD format and six-digit additions/deletions under NN 119/2026, decision 1423. */
final class HrKpd
{
    public const EFFECTIVE_DATE='2027-01-01';

    private const ADDED=[
        '06.10.10','16.11.30','16.12.10','16.12.99','46.18.29','46.21.19',
        '58.29.50','60.20.10','63.10.21','63.10.22','64.99.05','68.32.09',
    ];

    private const REMOVED=[
        '01.27.09','06.10.11','06.10.12','16.11.31','16.11.32','16.11.33',
        '16.12.00','42.99.23','60.20.11','60.20.12','60.20.13','63.10.20',
        '63.10.31','63.10.32','66.12.04','66.19.14','68.32.04',
    ];

    /** Transition delta, not the complete official catalogue. */
    public static function changes(): array
    {
        return ['effectiveDate'=>self::EFFECTIVE_DATE,'added'=>self::ADDED,'removed'=>self::REMOVED];
    }

    /**
     * Validate the existing dotted UBL profile and known transition restrictions.
     * Unknown/unchanged codes still require authoritative catalogue and product validation.
     */
    public static function validate(mixed $code,mixed $issueDate): string
    {
        if (!is_string($issueDate) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D',$issueDate,$date)!==1
            || !checkdate((int)$date[2],(int)$date[3],(int)$date[1])) {
            throw new InvalidArgumentException('Neispravan datum izdavanja za KPD klasifikaciju.');
        }
        if (!is_string($code) || preg_match('/\A[0-9]{2}\.[0-9]{2}\.[0-9]{2}\z/D',$code)!==1) {
            throw new InvalidArgumentException('KPD oznaka mora imati oblik NN.NN.NN.');
        }
        if (strcmp($issueDate,self::EFFECTIVE_DATE)<0 && in_array($code,self::ADDED,true)) {
            throw new InvalidArgumentException('KPD oznaka primjenjuje se od 1. siječnja 2027.');
        }
        if (strcmp($issueDate,self::EFFECTIVE_DATE)>=0 && in_array($code,self::REMOVED,true)) {
            throw new InvalidArgumentException('KPD oznaka brisana je od 1. siječnja 2027.');
        }
        return $code;
    }
}
