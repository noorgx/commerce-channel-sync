<?php

namespace App\Domain\Orders\Mappers;

use App\Domain\Orders\ChannelOrderData;
use App\Domain\Orders\OrderLineData;
use App\Domain\Orders\OrderState;
use Illuminate\Support\Carbon;

/** Shopify orders/create, orders/updated, orders/cancelled, orders/fulfilled webhook payloads. */
final class ShopifyOrderMapper
{
    /** @param array<string, mixed> $order */
    public static function fromWebhook(array $order): ChannelOrderData
    {
        $state = match (true) {
            ! empty($order['cancelled_at']) => OrderState::Cancelled,
            ($order['fulfillment_status'] ?? null) === 'fulfilled' => OrderState::Shipped,
            default => OrderState::Reserved,
        };
        $lines = [];
        foreach ($order['line_items'] ?? [] as $item) {
            if (! empty($item['sku'])) {
                $lines[] = new OrderLineData((string) $item['sku'], (int) $item['quantity']);
            }
        }

        return new ChannelOrderData('shopify', (string) $order['id'], $state,
            (string) ($order['fulfillment_status'] ?? $order['financial_status'] ?? 'open'),
            Carbon::parse($order['updated_at'])->utc(), Lines::merge($lines));
    }
}
