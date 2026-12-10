<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Operator-provisioned CRL stores and OCSP responders for explicitly pinned leaves. */
final class LivePkiPolicy
{
    /** @param CrlRefreshStore[] $stores @param array<string,array{issuer:string,endpoint:ApprovedPkiEndpoint}> $responders */
    public function __construct(private string $openssl,private string $roots,private array $stores,private array $responders,private string $intermediates='')
    {
        if (!array_is_list($stores) || count($stores)<1 || count($stores)>16 || count($responders)<1 || count($responders)>32) {
            throw new RuntimeException('Nepotpuna mrežna PKI konfiguracija.');
        }
        foreach ($stores as $store) {
            if (!$store instanceof CrlRefreshStore) {
                throw new RuntimeException('Neispravno CRL spremište.');
            }
        }
        foreach ($responders as $fingerprint=>$entry) {
            if (!is_string($fingerprint) || !preg_match('/^[a-f0-9]{64}$/D',$fingerprint) || !is_array($entry)
                || !is_string($entry['issuer']??null) || strlen($entry['issuer'])>65536
                || openssl_x509_read($entry['issuer'])===false || !($entry['endpoint']??null) instanceof ApprovedPkiEndpoint) {
                throw new RuntimeException('Neispravna OCSP konfiguracija certifikata.');
            }
        }
    }

    /** CRL chain and fresh nonce-bound OCSP are both required; no fallback. */
    public function assertValid(string $certificate): void
    {
        $fingerprint=openssl_x509_fingerprint($certificate,'sha256');
        if ($fingerprint===false || !isset($this->responders[$fingerprint])) {
            throw new RuntimeException('Certifikat nema neovisno konfiguriran OCSP responder.');
        }
        $entry=$this->responders[$fingerprint];
        $crls='';
        foreach ($this->stores as $store) {
            $crls.=$store->currentPem();
            if (strlen($crls)>16*1024*1024) {
                throw new RuntimeException('CRL paket prekoračuje ograničenje.');
            }
        }
        $chain=new CertificateRevocationPolicy($this->openssl,$this->roots,$crls,$this->intermediates);
        // The verifier requires the chain and the nonce-bound response.
        (new OcspResponseVerifier($this->openssl,$chain,$this->roots))
            ->checkOnline($certificate,$entry['issuer'],$entry['endpoint']);
    }
}
