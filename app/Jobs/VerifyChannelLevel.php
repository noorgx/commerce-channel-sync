<?php

namespace App\Jobs;

use App\Domain\Channels\GatewayRegistry;
use App\Domain\Sync\PushScheduler;
use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\SyncEvents;
use App\Models\ChannelListing;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A Shopify inventory webhook did not match what we expected. The webhook is a snapshot that may be older than our
 * last push, and an order's level change can arrive before the order itself, so nothing is judged from it. After a
 * settle delay this job reads the live value; only a mismatch seen twice, with no push owed, is a person's edit.
 */
final class VerifyChannelLevel implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const SETTLE_SECONDS = 15;

    public const RECHECK_SECONDS = 10;

    public int $uniqueFor = self::SETTLE_SECONDS;

    public int $tries = 0;           // throttle releases do not count (the inbound workers allow 1 try)

    public int $maxExceptions = 3;

    public function __construct(public readonly int $listingId, public readonly int $attempt = 1)
    {
        $this->onQueue('inbound');
    }

    /** A read that stays throttled this long is dropped: the next webhook or edit starts a new check. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function uniqueId(): string
    {
        return "{$this->listingId}:{$this->attempt}";
    }

    public function handle(GatewayRegistry $gateways, SyncEvents $events, PushScheduler $pushes): void
    {
        $listing = ChannelListing::with('channel')->find($this->listingId);
        if ($listing === null) {
            return;
        }
        if ($listing->dirty_version > $listing->pushed_version) {
            self::dispatch($this->listingId, $this->attempt)->delay(self::RECHECK_SECONDS);   // a push will reconcile first

            return;
        }
        try {
            $live = $gateways->for($listing->channel->code)->currentQuantity($listing);
        } catch (Throttled $e) {
            $this->release((int) ceil($e->retryAfterMs / 1000) + 1);

            return;
        }
        $expected = $listing->expectedChannelQty();
        if ($live === null || $live === $expected) {
            return;
        }
        if ($this->attempt === 1) {
            self::dispatch($this->listingId, 2)->delay(self::RECHECK_SECONDS);

            return;
        }

        $events->record('drift', "{$listing->channel->name} shows {$live}, expected {$expected}", $listing->channel_id, $listing->variant_id,
            ['channel' => $live, 'expected' => $expected]);
        $listing->update(['last_known_channel_qty' => $live, 'pending_channel_delta' => 0]);
        $pushes->force($listing->id);   // put the ledger value back
    }
}
