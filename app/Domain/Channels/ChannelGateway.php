<?php

namespace App\Domain\Channels;

use App\Models\ChannelListing;

/** What the sync needs from a channel. One implementation per channel; the simulator speaks all three APIs. */
interface ChannelGateway
{
    /** Set the sellable quantity of one listing to an absolute value. Throws Throttled when a rate limit says wait. */
    public function setQuantity(ChannelListing $listing, int $quantity, string $idempotencyKey): PushResult;

    /** What the channel shows now, when the API can tell (used after a compare-and-swap conflict). */
    public function currentQuantity(ChannelListing $listing): ?int;
}
