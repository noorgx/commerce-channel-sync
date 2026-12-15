<?php

namespace App\Domain\Orders;

use Illuminate\Support\Carbon;

/** An order as any channel reports it, already mapped to our state. Built by each channel's mapper. */
final readonly class ChannelOrderData
{
    /** @param list<OrderLineData> $lines */
    public function __construct(
        public string $channel,
        public string $externalId,
        public OrderState $state,
        public string $channelStatus,
        public Carbon $updatedAt,
        public array $lines,
    ) {}
}
