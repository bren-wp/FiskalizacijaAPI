<?php
declare(strict_types=1);

namespace Brendigo\Fiskalizacija;

use RuntimeException;

/** One bounded refresh pass for an external cron/systemd timer. No daemon or database. */
final class PkiRefreshScheduler
{
    /** @param array<string,array{store:CrlRefreshStore,endpoint:ApprovedPkiEndpoint}> $sources */
    public function __construct(private array $sources,private int $leadSeconds=3600)
    {
        if (count($sources)<1 || count($sources)>16 || $leadSeconds<60 || $leadSeconds>86400) {
            throw new RuntimeException('Neispravan PKI raspored.');
        }
        foreach ($sources as $name=>$source) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$name) || !is_array($source)
                || !($source['store']??null) instanceof CrlRefreshStore || !($source['endpoint']??null) instanceof ApprovedPkiEndpoint) {
                throw new RuntimeException('Neispravan PKI izvor.');
            }
        }
    }

    /** Each invocation uses the signed persisted expiry; errors never erase the old list. */
    public function tick(): array
    {
        $result=[];
        foreach ($this->sources as $name=>$source) {
            try {
                $meta=$source['store']->currentMetadata();
                if ($meta===null || $meta['from']>time()+60 || $meta['until']<=time()+$this->leadSeconds) {
                    $meta=$source['store']->refresh($source['endpoint']);
                    $state='refreshed';
                } else {
                    $state='current';
                }
                $source['store']->currentPem();
                $result[$name]=['state'=>$state,'nextUpdate'=>$meta['until'],'number'=>$meta['number']];
            } catch (RuntimeException $e) {
                $result[$name]=['state'=>'failed'];
            }
        }
        return $result;
    }
}
