<?php // tests/Load/HttpLoad.php
namespace App\Tests\Load;

/** Closed-loop HTTP driver: keeps `concurrency` requests in flight with curl_multi until `total` have finished. */
final class HttpLoad
{
    /**
     * @param ?\Closure $stop when it returns true no new request starts (use with a huge $total)
     * @param \Closure(int):array{url:string,body:?string,headers:list<string>} $make builds request number n
     * @return array{secs:float,rps:float,statuses:array<int,int>,lat:array<string,float|int>,transport_errors:int,bytes:int}
     */
    public static function run(\Closure $make, int $total, int $concurrency, ?\Closure $stop = null): array
    {
        $mh = curl_multi_init();
        $lat = [];
        $statuses = [];
        $errors = 0;
        $bytes = 0;
        $started = 0;
        $active = [];
        $t0 = microtime(true);
        $launch = function () use (&$started, &$active, $mh, $make, $total, $stop): void {
            if ($started >= $total || ($stop !== null && $stop())) return;
            $r = $make($started++);
            $ch = curl_init($r['url']);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $r['headers'], CURLOPT_TIMEOUT => 60, CURLOPT_FORBID_REUSE => false, CURLOPT_TCP_NODELAY => true]);
            if ($r['body'] !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $r['body']); }
            curl_multi_add_handle($mh, $ch);
            $active[(int) $ch] = $ch;
        };
        for ($i = 0; $i < $concurrency; $i++) $launch();
        while ($active !== []) {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                if ($info['result'] !== CURLE_OK) {
                    $errors++;
                } else {
                    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $statuses[$code] = ($statuses[$code] ?? 0) + 1;
                    $lat[] = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);
                    $bytes += (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
                }
                curl_multi_remove_handle($mh, $ch);
                unset($active[(int) $ch]);
                curl_close($ch);
                $launch();
            }
        }
        $secs = microtime(true) - $t0;
        curl_multi_close($mh);
        ksort($statuses);
        return ['secs' => $secs, 'rps' => count($lat) / max($secs, 1e-9), 'statuses' => $statuses, 'lat' => Stats::latency($lat), 'transport_errors' => $errors, 'bytes' => $bytes];
    }
}
