<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use OpenSSLAsymmetricKey;
use RuntimeException;

/** Calls a trusted operator-provisioned command, e.g. a restricted SSH client.
 * The authority signing key and state MUST live outside the local rollback domain.
 */
final class PkiExternalAnchor
{
    private OpenSSLAsymmetricKey $key;

    public function __construct(private array $command,private string $stream,string $publicKey)
    {
        PkiAnchorProtocol::stream($stream);
        if (!array_is_list($command) || count($command)<1 || count($command)>16
            || !is_string($command[0]) || !str_starts_with($command[0],DIRECTORY_SEPARATOR)
            || !is_file($command[0]) || !is_executable($command[0])) {
            throw new RuntimeException('Neispravna naredba vanjskog PKI sidra.');
        }
        foreach ($command as $arg) {
            if (!is_string($arg) || strlen($arg)>4096 || str_contains($arg,"\0")) {
                throw new RuntimeException('Neispravan argument PKI sidra.');
            }
        }
        $key=openssl_pkey_get_public($publicKey);
        PkiAnchorProtocol::key($key);
        $this->key=$key;
    }

    public function read(): array
    {
        return $this->exchange('read',null);
    }

    public function advance(array $metadata): void
    {
        $metadata=PkiAnchorProtocol::metadata($metadata);
        if ($this->exchange('advance',$metadata)!==$metadata) {
            throw new RuntimeException('Vanjsko PKI sidro nije potvrdilo novu granicu.');
        }
    }

    public function assertCurrent(array $metadata): void
    {
        if ($this->read()!==PkiAnchorProtocol::metadata($metadata)) {
            throw new RuntimeException('Lokalni CRL ne odgovara vanjskom PKI sidru.');
        }
    }

    private function exchange(string $action,?array $metadata): array
    {
        $request=PkiAnchorProtocol::json(['version'=>1,'stream'=>$this->stream,'nonce'=>bin2hex(random_bytes(32)),
            'action'=>$action,'metadata'=>$metadata]);
        [$exit,$out,$err]=PkiProcess::run([...$this->command,base64_encode($request)]);
        if ($exit!==0 || trim($err)!=='') {
            throw new RuntimeException('Vanjsko PKI sidro nije dostupno.');
        }
        $envelope=PkiAnchorProtocol::decode(trim($out));
        $body=is_string($envelope['body']??null)?base64_decode($envelope['body'],true):false;
        $sig=is_string($envelope['signature']??null)?base64_decode($envelope['signature'],true):false;
        if (count($envelope)!==2 || $body===false || $sig===false || openssl_verify($body,$sig,$this->key,OPENSSL_ALGO_SHA256)!==1) {
            throw new RuntimeException('Potpis vanjskog PKI sidra nije potvrđen.');
        }
        $response=PkiAnchorProtocol::decode($body);
        if (count($response)!==3 || ($response['version']??null)!==1
            || ($response['requestSha256']??null)!==hash('sha256',$request)) {
            throw new RuntimeException('Odgovor vanjskog PKI sidra ne pripada zahtjevu.');
        }
        return PkiAnchorProtocol::metadata($response['metadata']??null);
    }
}
