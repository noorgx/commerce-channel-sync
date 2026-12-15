<?php

namespace App\Domain\Sync;

use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\PushOutcome;
use App\Domain\Channels\PushResult;
use App\Domain\Inventory\Allocation;
use App\Domain\Inventory\StockLedger;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use Illuminate\Support\Facades\DB;

/**
 * Sends one listing its current sellable quantity. Reads the ledger at run time (so a queued job always sends the
 * latest value), skips the call when the channel already shows that number, and records the stock version it sent.
 */
final class StockPusher
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly StockLedger $ledger,
        private readonly SyncEvents $events,
    ) {}

    public function push(int $listingId): void
    {
        $listing = ChannelListing::with('channel')->findOrFail($listingId);
        if ($listing->dirty_version <= $listing->pushed_version || ! $listing->channel->enabled) {
            return;
        }
        $level = StockLevel::findOrFail($listing->variant_id);
        $version = $level->version;
        $pending = $listing->pending_channel_delta;          // channel order changes this push accounts for
        $quantity = Allocation::published($level->available(), $listing->channel->buffer, $listing->channel->allocation_pct);

        if ($listing->last_pushed_qty === $quantity && $listing->expectedChannelQty() === $quantity) {
            $this->markPushed($listing, $version, $quantity, $pending);    // channel already right: no API call

            return;
        }

        $gateway = $this->gateways->for($listing->channel->code);
        $key = "listing{$listing->id}-v{$version}";
        $result = $gateway->setQuantity($listing, $quantity, $key);

        if ($result->outcome === PushOutcome::Stale) {
            $result = $this->resolveDrift($listing, $result, $quantity, $key);
            $pending = 0;                                        // drift reset the pending delta: the channel value is known
            if ($result === null) {
                return;                                          // the ledger moved; its own push will follow
            }
        }

        if ($result->outcome === PushOutcome::Rejected) {
            $this->events->record('push_rejected', "{$listing->channel->name} refused quantity {$quantity}: {$result->reason}",
                $listing->channel_id, $listing->variant_id, ['version' => $version]);
            DB::update('update channel_listings set pushed_version = greatest(pushed_version, ?) where id = ?', [$version, $listing->id]);

            return;
        }

        $this->markPushed($listing, $version, $quantity, $pending);
    }

    /** Someone changed the quantity on the channel since our last push. Apply the channel's conflict rule. */
    private function resolveDrift(ChannelListing $listing, PushResult $stale, int $quantity, string $key): ?PushResult
    {
        $channelQty = $stale->channelQuantity;
        $expected = $listing->expectedChannelQty();
        $this->events->record('drift', "{$listing->channel->name} shows {$channelQty}, expected {$expected}",
            $listing->channel_id, $listing->variant_id, ['channel' => $channelQty, 'expected' => $expected]);
        // The channel's value is now known exactly, so earlier order changes are already inside it.
        $listing->update(['last_known_channel_qty' => $channelQty, 'pending_channel_delta' => 0]);

        if ($listing->channel->conflict_rule === 'channel_adjusts_ledger' && $channelQty !== null && $expected !== null) {
            $delta = $channelQty - $expected;
            $onHand = StockLevel::findOrFail($listing->variant_id)->on_hand;
            $this->ledger->setOnHand($listing->variant_id, max(0, $onHand + $delta), "channel:{$listing->channel->code}:{$listing->id}", 'channel_adjust');

            return null;
        }

        // ledger_wins: compare against what the channel has now and put our value back, once.
        return $this->gateways->for($listing->channel->code)->setQuantity($listing->fresh(), $quantity, $key.'-retry');
    }

    /** $accounted: the pending channel delta read before the push; orders that arrived during it stay pending. */
    private function markPushed(ChannelListing $listing, int $version, int $quantity, int $accounted): void
    {
        DB::update('update channel_listings set last_pushed_qty = ?, last_known_channel_qty = ?, last_pushed_at = now(),
            pending_channel_delta = pending_channel_delta - ?, pushed_version = greatest(pushed_version, ?) where id = ?',
            [$quantity, $quantity, $accounted, $version, $listing->id]);
    }
}
