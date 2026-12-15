<?php

namespace App\Domain\Sync;

use App\Jobs\PushStock;
use Illuminate\Support\Facades\DB;

/** Queues one push per channel listing that owes one. Duplicate requests collapse into the queued job. */
final class PushScheduler
{
    public function forVariant(int $variantId): void
    {
        $ids = DB::table('channel_listings')
            ->join('channels', 'channels.id', '=', 'channel_listings.channel_id')
            ->where('channel_listings.variant_id', $variantId)
            ->where('channels.enabled', true)
            ->whereColumn('channel_listings.dirty_version', '>', 'channel_listings.pushed_version')
            ->pluck('channel_listings.id');

        $ids->each(fn (int $id) => PushStock::dispatch($id));
    }

    /** Reconciler: anything still owing a push (a lost dispatch, a worker crash) is queued again. Returns how many. */
    public function owed(int $limit = 1000): int
    {
        $ids = DB::table('channel_listings')
            ->join('channels', 'channels.id', '=', 'channel_listings.channel_id')
            ->where('channels.enabled', true)
            ->whereColumn('channel_listings.dirty_version', '>', 'channel_listings.pushed_version')
            ->limit($limit)
            ->pluck('channel_listings.id');

        $ids->each(fn (int $id) => PushStock::dispatch($id));

        return $ids->count();
    }

    /**
     * Make listings owe a push even when stock has not changed (a channel edit to undo, a first connection),
     * and skip the "channel already right" shortcut. Null: every listing.
     *
     * The stock version is bumped, so the listing owes a real version. Inventing one above the stock version (as an
     * earlier version did) let the next real change land on the same number and look already pushed.
     */
    public function force(?int $listingId = null): void
    {
        DB::transaction(function () use ($listingId) {
            $scope = $listingId === null ? '' : ' where l.id = ?';
            $args = $listingId === null ? [] : [$listingId];
            DB::update('update stock_levels s join (select distinct l.variant_id from channel_listings l'.$scope.') v
                on v.variant_id = s.variant_id set s.version = s.version + 1', $args);
            DB::update('update channel_listings l join stock_levels s on s.variant_id = l.variant_id
                set l.dirty_version = s.version, l.last_pushed_qty = null'.$scope, $args);
        });
        $listingId === null ? $this->owed(100000) : PushStock::dispatch($listingId);
    }
}
