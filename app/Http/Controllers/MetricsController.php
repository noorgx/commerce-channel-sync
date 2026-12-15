<?php

namespace App\Http\Controllers;

use App\Domain\Sync\Metrics;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Prometheus text exposition: state from MySQL, counters and the lag histogram from Redis. */
final class MetricsController
{
    public function __invoke(): Response
    {
        $out = [];
        $gauge = function (string $name, string $help, iterable $rows) use (&$out) {
            $out[] = "# HELP {$name} {$help}";
            $out[] = "# TYPE {$name} gauge";
            foreach ($rows as $labels => $value) {
                $out[] = $name.($labels === '' ? '' : "{{$labels}}").' '.$value;
            }
        };

        $byChannel = fn (array $query) => collect($query)->mapWithKeys(fn ($r) => ["channel=\"{$r->code}\"" => (int) $r->n]);
        $gauge('sync_pushes_owed', 'Listings whose stock version is ahead of what the channel has',
            $byChannel(DB::select('select c.code, count(l.id) n from channels c left join channel_listings l on l.channel_id = c.id and l.dirty_version > l.pushed_version group by c.code')));
        $gauge('sync_orders', 'Orders stored, by channel', $byChannel(DB::select('select c.code, count(o.id) n from channels c left join channel_orders o on o.channel_id = c.id group by c.code')));
        $gauge('sync_oversold_orders', 'Orders that asked for more than was in stock', ['' => (int) DB::table('channel_orders')->where('oversold', true)->count()]);
        $gauge('sync_inbox_waiting', 'Webhook deliveries not processed yet', ['' => (int) DB::table('inbox')->whereNull('processed_at')->count()]);
        $gauge('sync_dead_letters', 'Jobs that used up their retries', ['' => (int) DB::table('failed_jobs')->count()]);
        $gauge('sync_events', 'Sync events by kind', collect(DB::select('select kind, count(*) n from sync_events group by kind'))->mapWithKeys(fn ($r) => ["kind=\"{$r->kind}\"" => (int) $r->n]));
        $gauge('queue_depth', 'Jobs waiting per queue', collect(['inbound', 'push'])->mapWithKeys(fn ($q) => ["queue=\"{$q}\"" => (int) Redis::connection()->llen("queues:{$q}")]));

        $out[] = '# TYPE sync_total counter';
        foreach (Metrics::counters() as $key => $value) {
            $out[] = "{$key} {$value}";
        }

        $h = Metrics::lagHistogram();
        $out[] = '# HELP sync_propagation_seconds Time from a stock change to the channel having it';
        $out[] = '# TYPE sync_propagation_seconds histogram';
        foreach ($h['buckets'] as $key => $value) {
            [$channel, $le] = explode('|', $key);
            $out[] = "sync_propagation_seconds_bucket{channel=\"{$channel}\",le=\"{$le}\"} {$value}";
            if ($le === '+Inf') {
                $out[] = "sync_propagation_seconds_count{channel=\"{$channel}\"} {$value}";
                $out[] = "sync_propagation_seconds_sum{channel=\"{$channel}\"} ".($h['sums'][$channel] ?? 0);
            }
        }

        return response(implode("\n", $out)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4']);
    }
}
