<?php

namespace App\Domain\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** What the admin and the alerts see: oversells, unknown SKUs, drift, channel edits, dead pushes. */
final class SyncEvents
{
    /** @param array<string, mixed> $context */
    public function record(string $kind, string $message, ?int $channelId = null, ?int $variantId = null, array $context = []): void
    {
        DB::table('sync_events')->insert([
            'kind' => $kind, 'message' => $message, 'channel_id' => $channelId, 'variant_id' => $variantId,
            'context' => $context === [] ? null : json_encode($context, JSON_THROW_ON_ERROR),
        ]);
        Log::warning("sync.{$kind}", ['message' => $message, 'channel_id' => $channelId, 'variant_id' => $variantId] + $context);
    }
}
