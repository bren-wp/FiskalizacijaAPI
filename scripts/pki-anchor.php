<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\PkiAnchorAuthority;

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
if ($argc!==3 || !str_starts_with($argv[1],DIRECTORY_SEPARATOR) || is_link($argv[1])
    || !is_file($argv[1]) || (DIRECTORY_SEPARATOR==='/' && (fileperms($argv[1])&0022)!==0)) {
    fwrite(STDERR,"Neispravna konfiguracija PKI sidra.\n");
    exit(2);
}
try {
    // Config is trusted local code. The remote wrapper must fix this path.
    $authority=require $argv[1];
    if (!$authority instanceof PkiAnchorAuthority) { throw new RuntimeException('Nedostaje PKI autoritet.'); }
    fwrite(STDOUT,$authority->respond($argv[2])."\n");
} catch (Throwable $e) {
    fwrite(STDERR,"PKI zahtjev nije potvrđen.\n");
    exit(1);
}
