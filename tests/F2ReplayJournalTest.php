<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F2ReplayJournal;
use PHPUnit\Framework\TestCase;

final class F2ReplayJournalTest extends TestCase
{
    public function testClaimsSurviveReconstructionAndSeparateEnvironments(): void
    {
        $path=sys_get_temp_dir().'/brendigo-replay-'.bin2hex(random_bytes(16));
        mkdir($path,0700);
        try {
            $first=new F2ReplayJournal($path);
            $first->claim('EDUC','request','local-1');
            $second=new F2ReplayJournal($path);
            $second->claim('PROD','request','local-1');
            $second->claim('EDUC','response','local-1');
            $this->expectException(RuntimeException::class);
            $second->claim('EDUC','request','local-1');
        } finally {
            foreach (glob($path.'/*')?:[] as $entry) {
                rmdir($entry);
            }
            rmdir($path);
        }
    }

    public function testMissingDirectoryRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new F2ReplayJournal('/nonexistent/brendigo-f2-journal');
    }
}
