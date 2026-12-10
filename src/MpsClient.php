<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Only an independently provisioned MPS base/IP may be contacted. */
final class MpsClient
{
    public function __construct(private string $base,private string $ip,private FiscalResponsePolicy $trusted,private ?CertificateRevocationPolicy $as4Policy=null,private ?TlsRevocationPolicy $tlsPolicy=null)
    {
        AmsDiscovery::assertBase($base);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)
            || preg_match('/^(?:0\.|100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.|19[28]\.0\.|198\.(?:18|19)\.|22[4-9]\.|23[0-9]\.)/',$ip)) {
            throw new RuntimeException('MPS zahtijeva neovisno odobrenu javnu IPv4 adresu.');
        }
    }

    public function fetch(string $candidate,string $scheme,string $identifier,string $document='Invoice'): array
    {
        if ($candidate!==$this->base) {
            throw new RuntimeException('AMS kandidat nije neovisno odobren.');
        }
        if ($this->as4Policy===null) {
            throw new RuntimeException('Za MPS dohvat potrebna je zasebna AS4 politika provjere certifikata.');
        }
        if ($this->tlsPolicy===null) {
            throw new RuntimeException('Za MPS dohvat obvezna je TLS politika opoziva.');
        }
        $this->trusted->requireRevocation();
        $this->trusted->activeCertificates();
        $url=AmsDiscovery::metadataUrl($candidate,$scheme,$identifier,$document);
        $host=parse_url($url,PHP_URL_HOST);
        $port=parse_url($url,PHP_URL_PORT)??443;
        $tls=$this->tlsPolicy->prepare();
        $ch=curl_init();
        if ($ch===false) {
            throw new RuntimeException('MPS transport nije dostupan.');
        }
        $xml='';
        try {
            $tls->apply($ch);
            if (!curl_setopt_array($ch,[
                CURLOPT_URL=>$url,CURLOPT_HTTPGET=>true,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
                CURLOPT_RESOLVE=>[$host.':'.$port.':'.$this->ip],
                CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_RETURNTRANSFER=>false,
                CURLOPT_HTTPHEADER=>['Accept: application/xml, text/xml'],
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$xml): int {
                    if (strlen($xml)+strlen($chunk)>2*1024*1024) {
                        return 0;
                    }
                    $xml.=$chunk;
                    return strlen($chunk);
                },
            ]) || curl_exec($ch)===false || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200
                || curl_getinfo($ch,CURLINFO_PRIMARY_IP)!==$this->ip
                || !in_array(strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0])),['application/xml','text/xml'],true)) {
                throw new RuntimeException('MPS dohvat nije potvrđen.');
            }
            return MpsMetadataVerifier::verify($xml,$scheme,$identifier,$document,$this->trusted,$this->as4Policy);
        } finally {
            curl_close($ch);
            $tls->close();
        }
    }
}
