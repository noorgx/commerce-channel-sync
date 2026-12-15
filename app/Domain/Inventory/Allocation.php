<?php

namespace App\Domain\Inventory;

final class Allocation
{
    /**
     * How many units a channel may sell: what is free, minus the units held back for it, times its share.
     * Rounded down: a channel is never promised a unit we may not have.
     */
    public static function published(int $available, int $buffer, int $allocationPct): int
    {
        return intdiv(max(0, $available - $buffer) * max(0, min(100, $allocationPct)), 100);
    }
}
