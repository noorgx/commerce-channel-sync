<?php

namespace App\Domain\Orders\Mappers;

use App\Domain\Orders\ChannelOrderData;
use App\Domain\Orders\OrderLineData;
use App\Domain\Orders\OrderState;
use Illuminate\Support\Carbon;

/** Amazon Orders API 2026-01-01 searchOrders (order.fulfillment.fulfillmentStatus, orderItems[].product.sellerSku). */
final class AmazonOrderMapper
{
    /** @param array<string, mixed> $order */
    public static function fromSearch(array $order): ChannelOrderData
    {
        $status = (string) ($order['fulfillment']['fulfillmentStatus'] ?? '');
        $state = match ($status) {
            'PENDING_AVAILABILITY', 'PENDING', 'UNSHIPPED', 'PARTIALLY_SHIPPED' => OrderState::Reserved,
            'SHIPPED' => OrderState::Shipped,
            'CANCELLED', 'UNFULFILLABLE' => OrderState::Cancelled,
            default => throw new \UnexpectedValueException("unknown Amazon fulfillment status {$status}"),
        };
        $lines = [];
        foreach ($order['orderItems'] ?? [] as $item) {
            if (! empty($item['product']['sellerSku'])) {
                $lines[] = new OrderLineData((string) $item['product']['sellerSku'], (int) $item['quantityOrdered']);
            }
        }

        return new ChannelOrderData('amazon', (string) $order['orderId'], $state, $status,
            Carbon::parse($order['lastUpdatedTime'])->utc(), Lines::merge($lines));
    }
}
