<?php

namespace App\Domain\Orders;

use App\Domain\Inventory\StockLedger;
use App\Domain\Sync\SyncEvents;
use App\Models\Channel;
use App\Models\ChannelOrder;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;

/**
 * Applies an order event from any channel. Safe to repeat and to receive out of order:
 * the order row is locked, older events are ignored, and only forward state changes touch stock.
 */
final class OrderIntake
{
    public function __construct(private readonly StockLedger $ledger, private readonly SyncEvents $events) {}

    public function apply(ChannelOrderData $data): void
    {
        $channel = Channel::where('code', $data->channel)->firstOrFail();

        DB::transaction(function () use ($channel, $data) {
            // Insert first, then lock the row that now exists. Locking a row that does not exist yet (SELECT ... FOR
            // UPDATE) takes an InnoDB gap lock, and two concurrent inserts into the same gap deadlock each other.
            $created = DB::table('channel_orders')->insertOrIgnore([
                'channel_id' => $channel->id, 'external_id' => $data->externalId, 'state' => OrderState::Reserved->value,
                'channel_status' => $data->channelStatus, 'placed_at' => $data->updatedAt, 'channel_updated_at' => $data->updatedAt,
                'created_at' => now(), 'updated_at' => now(),
            ]) === 1;
            $order = ChannelOrder::where('channel_id', $channel->id)->where('external_id', $data->externalId)->lockForUpdate()->firstOrFail();

            if ($created) {
                $this->create($channel, $order, $data);

                return;
            }
            if ($order->channel_updated_at !== null && $data->updatedAt->lt($order->channel_updated_at)) {
                return;                                     // a late copy of an older event
            }
            $current = OrderState::from($order->state);
            $order->fill(['channel_status' => $data->channelStatus, 'channel_updated_at' => $data->updatedAt]);
            if ($current->isFinal() || $data->state === $current) {
                $order->save();                             // never reopen; nothing to do for stock

                return;
            }
            foreach ($order->lines()->whereNotNull('variant_id')->get() as $line) {
                if ($data->state === OrderState::Cancelled) {
                    $this->channelExpects($channel->id, $line->variant_id, $line->quantity);   // the channel restocks it
                }
                if ($line->reserved_quantity > 0) {
                    $ref = "{$data->channel}:{$data->externalId}";
                    $data->state === OrderState::Shipped
                        ? $this->ledger->ship($line->variant_id, $line->reserved_quantity, $ref)
                        : $this->ledger->release($line->variant_id, $line->reserved_quantity, $ref);
                }
            }
            $order->state = $data->state->value;
            $order->save();
        }, attempts: 3);   // a deadlock is retried as a whole
    }

    private function create(Channel $channel, ChannelOrder $order, ChannelOrderData $data): void
    {
        $ref = "{$data->channel}:{$data->externalId}";
        $variants = Variant::whereIn('sku', array_map(fn ($l) => $l->sku, $data->lines))->pluck('id', 'sku');
        $short = false;

        // Stock rows are locked in variant id order, so two multi-line orders never wait on each other in a circle.
        $lines = $data->lines;
        usort($lines, fn ($a, $b) => ($variants[$a->sku] ?? PHP_INT_MAX) <=> ($variants[$b->sku] ?? PHP_INT_MAX));
        foreach ($lines as $line) {
            $variantId = $variants[$line->sku] ?? null;
            $reserved = 0;
            if ($variantId === null) {
                $this->events->record('unknown_sku', "Order {$data->externalId} has SKU {$line->sku}, which is not in the catalog", $channel->id);
            } else {
                $reserved = $this->ledger->reserve($variantId, $line->quantity, $ref);
                $short = $short || $reserved < $line->quantity;
            }
            $order->lines()->create(['variant_id' => $variantId, 'sku' => $line->sku, 'quantity' => $line->quantity, 'reserved_quantity' => $reserved]);
            if ($variantId !== null && $data->state !== OrderState::Cancelled) {
                $this->channelExpects($channel->id, $variantId, -$line->quantity);   // the channel took it off its own stock
            }
        }

        if ($short) {
            $order->update(['oversold' => true]);
            $this->events->record('oversold', "Order {$data->externalId} on {$channel->name} wants more than was in stock", $channel->id,
                context: ['order' => $data->externalId]);
        }

        // First seen already shipped or cancelled (for example after downtime): finish it in the same transaction.
        if ($data->state !== OrderState::Reserved) {
            foreach ($order->lines()->whereNotNull('variant_id')->where('reserved_quantity', '>', 0)->get() as $line) {
                $data->state === OrderState::Shipped
                    ? $this->ledger->ship($line->variant_id, $line->reserved_quantity, $ref)
                    : $this->ledger->release($line->variant_id, $line->reserved_quantity, $ref);
            }
            $order->update(['state' => $data->state->value]);
        }
    }

    /** The channel changes its own stock for its orders before our next push: remember it so it is not taken for an edit. */
    private function channelExpects(int $channelId, int $variantId, int $delta): void
    {
        DB::update('update channel_listings set pending_channel_delta = pending_channel_delta + ? where channel_id = ? and variant_id = ?',
            [$delta, $channelId, $variantId]);
    }
}
