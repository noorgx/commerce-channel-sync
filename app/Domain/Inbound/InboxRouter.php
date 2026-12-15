<?php

namespace App\Domain\Inbound;

use App\Domain\Orders\Mappers\ShopifyOrderMapper;
use App\Domain\Orders\OrderIntake;
use App\Domain\Sync\ChannelInventoryEvents;
use App\Jobs\FetchTiktokOrders;

/** Topic -> handler. Topics nobody handles are acknowledged and kept in the inbox for audit. */
final class InboxRouter
{
    public function __construct(
        private readonly OrderIntake $orders,
        private readonly ChannelInventoryEvents $inventory,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return bool true when the delivery is finished now; false when another job finishes it
     */
    public function route(string $topic, array $payload): bool
    {
        match ($topic) {
            'orders/create', 'orders/updated', 'orders/cancelled', 'orders/fulfilled', 'orders/paid' => $this->orders->apply(ShopifyOrderMapper::fromWebhook($payload)),
            'inventory_levels/update' => $this->inventory->shopifyLevelUpdated($payload),
            'tiktok:71' => $this->inventory->tiktokInventoryChanged($payload['data']),
            default => null,
        };
        if ($topic === 'tiktok:1' || $topic === 'tiktok:11') {
            // TikTok order webhooks carry only id and status. Orders are fetched 50 at a time (Get Order Detail takes
            // up to 50 ids) by FetchTiktokOrders, which marks these deliveries processed.
            FetchTiktokOrders::dispatch();

            return false;
        }

        return true;
    }
}
