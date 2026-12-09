<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\PkiRefreshScheduler;

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit(1);
}

if ($argc!==2 || !str_starts_with($argv[1],DIRECTORY_SEPARATOR) || is_link($argv[1])) {
    fwrite(STDERR,"Uporaba: php scripts/pki-refresh.php /apsolutna/putanja/pki-config.php\n");
    exit(2);
}
$config=realpath($argv[1]);
if ($config===false || !is_file($config) || !is_readable($config)
    || (DIRECTORY_SEPARATOR==='/' && (fileperms($config)&0022)!==0)) {
    fwrite(STDERR,"PKI konfiguracija nije dostupna ili nije zaštićena od upisa drugih korisnika.\n");
    exit(2);
}

try {
    // Trusted local PHP configuration bootstraps the application's Composer autoloader.
    $scheduler=require $config;
    if (!$scheduler instanceof PkiRefreshScheduler) {
        throw new RuntimeException('Nedostaje PKI raspoređivač.');
    }
    $result=$scheduler->tick();
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n");
    exit(in_array('failed',array_column($result,'state'),true)?1:0);
} catch (Throwable $e) {
    // Do not leak local paths, certificate details or configuration to cron logs.
    fwrite(STDERR,"PKI osvježavanje nije potvrđeno.\n");
    exit(1);
}
