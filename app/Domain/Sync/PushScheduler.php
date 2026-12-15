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
}
