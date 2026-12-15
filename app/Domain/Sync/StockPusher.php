<?php

namespace App\Domain\Sync;

use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\PushOutcome;
use App\Domain\Channels\PushResult;
use App\Domain\Inventory\Allocation;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends one listing its current sellable quantity. Reads the ledger at run time (so a queued job always sends the
 * latest value), skips the call when the channel already shows that number, and records the stock version it sent.
 */
final class StockPusher
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly SyncEvents $events,
    ) {}

    public function push(int $listingId): void
    {
        $listing = ChannelListing::with('channel')->findOrFail($listingId);
        if ($listing->dirty_version <= $listing->pushed_version || ! $listing->channel->enabled) {
            return;
        }
        $level = StockLevel::findOrFail($listing->variant_id);
        // The version this push settles: the stock version, or the dirty version a forced push set above it (a SKU
        // whose stock never changed has version 0). A change during the push raises dirty_version past it again.
        $version = max($level->version, $listing->dirty_version);
        // Lag is measured only for a real stock change after an earlier push. A forced push (resync, channel edit to undo)
        // clears last_pushed_qty and lowers pushed_version on purpose, so it is not counted.
        $stockDriven = $listing->last_pushed_qty !== null && $level->version > $listing->pushed_version;
        $pending = $listing->pending_channel_delta;          // channel order changes this push accounts for
        $quantity = Allocation::published($level->available(), $listing->channel->buffer, $listing->channel->allocation_pct);

        if ($listing->last_pushed_qty === $quantity && $listing->expectedChannelQty() === $quantity) {
            $this->markPushed($listing, $version, $quantity, $pending, false);    // channel already right: no API call

            return;
        }

        $gateway = $this->gateways->for($listing->channel->code);
        $result = $gateway->setQuantity($listing, $quantity, self::key($listing, $version));
        Metrics::count('sync_pushes_total', ['channel' => $listing->channel->code, 'outcome' => strtolower($result->outcome->name)]);

        if ($result->outcome === PushOutcome::Stale) {
            $result = $this->retryAgainstCurrent($listing, $result, $quantity, $version);
            $pending = 0;                                        // the channel value is now known exactly
        }

        if ($result->outcome === PushOutcome::Rejected) {
            $this->events->record('push_rejected', "{$listing->channel->name} refused quantity {$quantity}: {$result->reason}",
                $listing->channel_id, $listing->variant_id, ['version' => $version]);
            DB::update('update channel_listings set pushed_version = greatest(pushed_version, ?) where id = ?', [$version, $listing->id]);

            return;
        }

        $this->markPushed($listing, $version, $quantity, $pending, $stockDriven);
    }

    /**
     * The channel value was not the one we expected (Shopify compare-and-swap). Its API gives no cause: most often an
     * order placed there a moment ago whose webhook is still on its way. So it is never treated as a manual edit here:
     * retry once against what the channel shows now, and count it. Manual edits are found from inventory events
     * (ChannelInventoryEvents), where the cause can be judged.
     */
    private function retryAgainstCurrent(ChannelListing $listing, PushResult $stale, int $quantity, int $version): PushResult
    {
        Log::info('sync.cas_retry', ['listing' => $listing->id, 'channel' => $stale->channelQuantity, 'expected' => $listing->expectedChannelQty()]);
        Metrics::count('sync_cas_retries_total', ['channel' => $listing->channel->code]);
        $listing->update(['last_known_channel_qty' => $stale->channelQuantity, 'pending_channel_delta' => 0]);
        $fresh = $listing->fresh();

        return $this->gateways->for($listing->channel->code)->setQuantity($fresh, $quantity, self::key($fresh, $version));
    }

    /**
     * The key names the change: this listing, this stock version, replacing this channel value. A retry of the same
     * request reuses it (the provider applies it once); a new attempt against a different channel value gets a new key,
     * so a provider that replays cached answers per key cannot swallow it.
     */
    private static function key(ChannelListing $listing, int $version): string
    {
        return "listing{$listing->id}-v{$version}-from".($listing->expectedChannelQty() ?? 'none');
    }

    /** $accounted: the pending channel delta read before the push; orders that arrived during it stay pending. */
    private function markPushed(ChannelListing $listing, int $version, int $quantity, int $accounted, bool $stockDriven): void
    {
        $changedAt = StockLevel::where('variant_id', $listing->variant_id)->value('updated_at');
        if ($stockDriven && $changedAt !== null) {
            Metrics::lag($listing->channel->code, max(0, now()->diffInMilliseconds($changedAt, true) / 1000));
        }
        DB::update('update channel_listings set last_pushed_qty = ?, last_known_channel_qty = ?, last_pushed_at = now(),
            pending_channel_delta = pending_channel_delta - ?, pushed_version = greatest(pushed_version, ?) where id = ?',
            [$quantity, $quantity, $accounted, $version, $listing->id]);
    }
}
