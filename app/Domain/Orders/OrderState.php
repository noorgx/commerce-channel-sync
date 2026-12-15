<?php

namespace App\Domain\Orders;

/** The one state machine every channel's statuses map to. Only forward moves: reserved -> shipped | cancelled. */
enum OrderState: string
{
    case Reserved = 'reserved';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';

    public function isFinal(): bool
    {
        return $this !== self::Reserved;
    }
}
