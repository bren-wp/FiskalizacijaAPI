<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Trajne, atomarne oznake pokušaja. Direktorij mora biti privatan i trajan. */
final class F2ReplayJournal
{
    private string $directory;

    public function __construct(string $directory)
    {
        $path = realpath($directory);
        if ($path === false || !is_dir($path) || !is_writable($path) || is_link($directory)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0077) !== 0)) {
            throw new RuntimeException('F2 dnevnik zahtijeva postojeći privatni direktorij (0700).');
        }
        $this->directory = $path;
    }

    /** Atomski rezervira identifikator. Ne briše se nakon nepoznatog ishoda. */
    public function claim(string $environment,string $kind,string $identifier): void
    {
        if (!in_array($environment,['EDUC','PROD'],true)
            || !in_array($kind,['request','response','server-id'],true)
            || $identifier === '' || strlen($identifier)>512) {
            throw new RuntimeException('Neispravan identifikator F2 dnevnika.');
        }
        $path = $this->directory.DIRECTORY_SEPARATOR.hash('sha256',$environment."\0".$kind."\0".$identifier);
        // mkdir is an atomic exclusive reservation on a supported local filesystem.
        // Never remove a successful claim, even when later processing fails.
        if (!@mkdir($path,0700)) {
            throw new RuntimeException('Ponovljeni F2 identifikator ili nedostupan dnevnik; ishod zahtijeva provjeru.');
        }
    }
}
