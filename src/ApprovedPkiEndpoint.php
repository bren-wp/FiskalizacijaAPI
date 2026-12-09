<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** Explicitly provisioned HTTPS endpoint, pinned to a public IPv4 address. */
final class ApprovedPkiEndpoint
{
    public function __construct(private string $url,private string $ip)
    {
        // CRL paths may include a filename extension; the rest of the origin profile is identical.
        $parts=parse_url($url);
        if ($parts===false || !preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9_.-]+)*/?$~D',$url)
            || preg_match('~/(?:\.{1,2})(?:/|$)~',$parts['path']??'')) {
            throw new RuntimeException('Neispravan odobreni PKI URL.');
        }
        AmsDiscovery::assertBase(preg_replace('~(https://[^/]+).*~','$1',$url));
        // Reject reserved, private, shared, documentation and multicast ranges.
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)
            || preg_match('/^(?:0\.|100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|192\.0\.|192\.88\.99\.|198\.(?:18|19)\.|198\.51\.100\.|203\.0\.113\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/',$ip)) {
            throw new RuntimeException('PKI odredište mora imati odobrenu javnu IPv4 adresu.');
        }
    }

    public function request(?string $body,string $accept,int $maxBytes): string
    {
        if ($maxBytes<1 || $maxBytes>16*1024*1024 || ($body!==null && strlen($body)>65536)
            || !in_array($accept,['application/ocsp-response','application/pkix-crl'],true)) {
            throw new RuntimeException('Neispravan PKI zahtjev.');
        }
        $host=parse_url($this->url,PHP_URL_HOST);
        $port=parse_url($this->url,PHP_URL_PORT)??443;
        $ch=curl_init();
        if ($ch===false) {
            throw new RuntimeException('PKI transport nije dostupan.');
        }
        $response='';
        $headers=['Accept: '.$accept,'Expect:'];
        $opts=[
            CURLOPT_URL=>$this->url,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
            CURLOPT_RESOLVE=>[$host.':'.$port.':'.$this->ip],
            CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$response,$maxBytes): int {
                if (strlen($response)+strlen($chunk)>$maxBytes) {
                    return 0;
                }
                $response.=$chunk;
                return strlen($chunk);
            },
        ];
        if ($body!==null) {
            $opts[CURLOPT_POST]=true;
            $opts[CURLOPT_POSTFIELDS]=$body;
            $headers[]='Content-Type: application/ocsp-request';
        } else {
            $opts[CURLOPT_HTTPGET]=true;
        }
        $opts[CURLOPT_HTTPHEADER]=$headers;
        try {
            if (!curl_setopt_array($ch,$opts) || curl_exec($ch)===false
                || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200 || curl_getinfo($ch,CURLINFO_PRIMARY_IP)!==$this->ip
                || strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]))!==$accept
                || $response==='') {
                throw new RuntimeException('PKI mrežni odgovor nije potvrđen.');
            }
            return $response;
        } finally {
            curl_close($ch);
        }
    }
}
