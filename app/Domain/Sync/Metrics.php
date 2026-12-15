<?php

namespace App\Domain\Sync;

use Illuminate\Support\Facades\Redis;

/**
 * Counters and one histogram in Redis, shared by every worker, read by /metrics. No client library: the Prometheus
 * text format is a few lines, and Redis keeps the numbers across Octane workers and Horizon processes.
 */
final class Metrics
{
    /** Seconds from a stock change to the channel having it. */
    public const LAG_BUCKETS = [0.5, 1, 2, 5, 10, 30, 60, 120, 300];

    /** @param array<string, string> $labels */
    public static function count(string $name, array $labels = [], int $by = 1): void
    {
        Redis::hincrby('metrics:counters', self::key($name, $labels), $by);
    }

    public static function lag(string $channel, float $seconds): void
    {
        foreach (self::LAG_BUCKETS as $le) {
            if ($seconds <= $le) {
                Redis::hincrby('metrics:lag', "{$channel}|{$le}", 1);
            }
        }
        Redis::hincrby('metrics:lag', "{$channel}|+Inf", 1);
        Redis::hincrbyfloat('metrics:lag_sum', $channel, $seconds);
    }

    /** @return array<string, int> */
    public static function counters(): array
    {
        return array_map('intval', Redis::hgetall('metrics:counters') ?: []);
    }

    /** @return array{buckets: array<string, int>, sums: array<string, float>} */
    public static function lagHistogram(): array
    {
        return ['buckets' => array_map('intval', Redis::hgetall('metrics:lag') ?: []), 'sums' => array_map('floatval', Redis::hgetall('metrics:lag_sum') ?: [])];
    }

    /** @param array<string, string> $labels */
    private static function key(string $name, array $labels): string
    {
        ksort($labels);
        $l = implode(',', array_map(fn ($k, $v) => $k.'="'.addslashes((string) $v).'"', array_keys($labels), $labels));

        return $l === '' ? $name : "{$name}{{$l}}";
    }
}
