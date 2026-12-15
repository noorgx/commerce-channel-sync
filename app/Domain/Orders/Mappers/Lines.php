<?php

namespace App\Domain\Orders\Mappers;

use App\Domain\Orders\OrderLineData;

final class Lines
{
    /**
     * One line per SKU, in first-seen order.
     *
     * @param  list<OrderLineData>  $lines
     * @return list<OrderLineData>
     */
    public static function merge(array $lines): array
    {
        $bySku = [];
        foreach ($lines as $line) {
            $bySku[$line->sku] = ($bySku[$line->sku] ?? 0) + $line->quantity;
        }

        return array_map(fn ($sku, $qty) => new OrderLineData((string) $sku, $qty), array_keys($bySku), $bySku);
    }
}
