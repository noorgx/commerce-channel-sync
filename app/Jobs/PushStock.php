<?php

namespace App\Jobs;

use App\Domain\Sync\Metrics;
use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\StockPusher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Push one listing's current quantity to its channel. Unique until it starts: ten stock changes while one push waits
 * become one push, and a change during a running push queues exactly one more. The quantity is read when the job runs,
 * so it always sends the latest value.
 */
final class PushStock implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 0;           // throttling releases do not count; real failures are capped by maxExceptions

    public int $maxExceptions = 5;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $listingId)
    {
        $this->onQueue('push');
    }

    public function uniqueId(): string
    {
        return (string) $this->listingId;
    }

    /**
     * One push per listing at a time: two overlapping pushes would both subtract the same pending channel delta,
     * and compare-and-swap needs one writer. A second worker waits a second and tries again.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->listingId))->releaseAfter(1)->expireAfter(30)];
    }

    public function handle(StockPusher $pusher): void
    {
        try {
            $pusher->push($this->listingId);
        } catch (Throttled $e) {
            Metrics::count('sync_throttled_total', ['channel' => $e->channel]);
            $this->release((int) ceil($e->retryAfterMs / 1000) + random_int(0, 1));   // jitter spreads the retries
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }
}
