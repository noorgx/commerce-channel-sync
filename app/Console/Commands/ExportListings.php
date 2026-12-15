<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Allocation;
use App\Models\ChannelListing;
use Illuminate\Console\Command;

/** Listings as JSON with their sellable quantity per channel (used to seed the simulator and to check convergence). */
final class ExportListings extends Command
{
    protected $signature = 'channels:export-listings';

    protected $description = 'Print every channel listing with the quantity the channel should show';

    public function handle(): int
    {
        $rows = ChannelListing::with(['channel', 'variant.stock'])->get()->map(fn (ChannelListing $l) => [
            'channel' => $l->channel->code,
            'id' => $l->external_variant_id,
            'sku' => $l->variant->sku,
            'warehouse' => $l->external_location_id,
            'expected' => Allocation::published($l->variant->stock->available(), $l->channel->buffer, $l->channel->allocation_pct),
            'on_hand' => $l->variant->stock->on_hand,
            'reserved' => $l->variant->stock->reserved,
        ]);
        $this->line($rows->toJson());

        return self::SUCCESS;
    }
}
