<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Bounded, shell-free execution of an operator-selected local PKI runtime. */
final class PkiProcess
{
    public static function run(array $command): array
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('Lokalni PKI proces nije dostupan.');
        }
        $proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['LC_ALL'=>'C']);
        if (!is_resource($proc)) {
            throw new RuntimeException('PKI proces nije pokrenut.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1],false);
        stream_set_blocking($pipes[2],false);
        $out=''; $err=''; $exit=-1;
        $deadline=hrtime(true)+10_000_000_000;
        try {
            do {
                $out.=fread($pipes[1],8192);
                $err.=fread($pipes[2],8192);
                if (strlen($out)+strlen($err)>65536 || hrtime(true)>$deadline) {
                    proc_terminate($proc,9);
                    throw new RuntimeException('PKI proces prekoračio je ograničenja.');
                }
                $status=proc_get_status($proc);
                if (!$status['running'] && $status['exitcode']>=0) {
                    $exit=$status['exitcode'];
                }
                if ($status['running'] || !feof($pipes[1]) || !feof($pipes[2])) {
                    usleep(10000);
                }
            } while ($status['running'] || !feof($pipes[1]) || !feof($pipes[2]));
        } finally {
            fclose($pipes[1]); fclose($pipes[2]);
            $close=proc_close($proc);
        }
        return [$exit===-1?$close:$exit,$out,$err];
    }
}
