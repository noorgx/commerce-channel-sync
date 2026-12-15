<?php

namespace App\Domain\Sync;

use App\Domain\Inventory\StockLedger;
use App\Jobs\VerifyChannelLevel;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use Illuminate\Support\Facades\DB;

/**
 * Stock changes reported by a channel. Only edits made by a person on the channel are conflicts: our own pushes
 * echo back, and order changes arrive through order events.
 */
final class ChannelInventoryEvents
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly PushScheduler $pushes,
        private readonly SyncEvents $events,
    ) {}

    /**
     * TikTok webhook type 71 (Inventory Changed By Shop) data. Each change names its trigger_source; only
     * manual_adjustment (a seller edit in Seller Center) counts. api_sync is our push, order_* the order webhooks.
     *
     * @param  array<string, mixed>  $data
     */
    public function tiktokInventoryChanged(array $data): void
    {
        $listing = $this->listing('tiktok', (string) $data['sku_id']);
        if ($listing === null) {
            return;
        }
        /** @var list<array{trigger_source?: string, available_quantity_delta?: int}> $changes */
        $changes = $data['change_detail'] ?? [];
        $delta = (int) collect($changes)->where('trigger_source', 'manual_adjustment')->sum('available_quantity_delta');
        if ($delta === 0) {
            return;
        }
        $this->channelEdit($listing, (int) $delta);
    }

    /**
     * Shopify inventory_levels/update. It does not say why the level moved, and it may be older than our last push,
     * so it only schedules a settled read of the live value (VerifyChannelLevel). Shopify edits are put back, never applied.
     *
     * @param  array<string, mixed>  $payload
     */
    public function shopifyLevelUpdated(array $payload): void
    {
        $listing = $this->listing('shopify', 'gid://shopify/InventoryItem/'.$payload['inventory_item_id']);
        if ($listing === null || (int) $payload['available'] === $listing->expectedChannelQty()) {
            return;                                          // our own push, or an order we already expect
        }
        // A snapshot that may be older than our last push: verify the live value once things settle.
        VerifyChannelLevel::dispatch($listing->id)->delay(VerifyChannelLevel::SETTLE_SECONDS);
    }

    private function channelEdit(ChannelListing $listing, int $delta): void
    {
        $channel = $listing->channel;
        $this->events->record('channel_edit', "{$channel->name}: stock changed by {$delta} on the channel ({$channel->conflict_rule})",
            $channel->id, $listing->variant_id, ['delta' => $delta]);

        if ($channel->conflict_rule === 'channel_adjusts_ledger') {
            $onHand = StockLevel::findOrFail($listing->variant_id)->on_hand;
            $this->ledger->setOnHand($listing->variant_id, max(0, $onHand + $delta), "channel:{$channel->code}:{$listing->id}", 'channel_adjust');

            return;
        }
        // ledger_wins: the channel now shows our value plus the edit; push ours back.
        DB::update('update channel_listings set last_known_channel_qty = coalesce(last_known_channel_qty, 0) + ? where id = ?', [$delta, $listing->id]);
        $this->owePush($listing);
    }

    private function owePush(ChannelListing $listing): void
    {
        $this->pushes->force($listing->id);
    }

    private function listing(string $channelCode, string $externalId): ?ChannelListing
    {
        $channel = Channel::where('code', $channelCode)->first();

        return $channel === null ? null : ChannelListing::with('channel')->where('channel_id', $channel->id)
            ->where('external_variant_id', $externalId)->first();
    }
}
