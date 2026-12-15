<?php

namespace App\Domain\Orders\Mappers;

use App\Domain\Orders\ChannelOrderData;
use App\Domain\Orders\OrderLineData;
use App\Domain\Orders\OrderState;
use Illuminate\Support\Carbon;

/**
 * TikTok Shop Get Order Detail (202507). Each line item is one unit; a virtual bundle lists its parts in
 * combined_listing_skus with sku_count, and the parts are what leaves the warehouse.
 */
final class TiktokOrderMapper
{
    /** @param array<string, mixed> $order */
    public static function fromOrderDetail(array $order): ChannelOrderData
    {
        $lines = [];
        foreach ($order['line_items'] ?? [] as $item) {
            $parts = $item['combined_listing_skus'] ?? [];
            if ($parts !== []) {
                foreach ($parts as $part) {
                    $lines[] = new OrderLineData((string) $part['seller_sku'], (int) $part['sku_count']);
                }
            } elseif (! empty($item['seller_sku'])) {
                $lines[] = new OrderLineData((string) $item['seller_sku'], 1);
            }
        }

        return new ChannelOrderData('tiktok', (string) $order['id'], self::state((string) $order['status']), (string) $order['status'],
            Carbon::createFromTimestampUTC((int) $order['update_time']), Lines::merge($lines));
    }

    public static function state(string $status): OrderState
    {
        return match ($status) {
            'UNPAID', 'ON_HOLD', 'AWAITING_SHIPMENT', 'AWAITING_COLLECTION' => OrderState::Reserved,
            'IN_TRANSIT', 'DELIVERED', 'COMPLETED' => OrderState::Shipped,
            'CANCELLED', 'CANCEL' => OrderState::Cancelled,
            default => throw new \UnexpectedValueException("unknown TikTok order status {$status}"),
        };
    }
}
