<?php

namespace App\Domain\Inbound;

use App\Domain\Channels\TiktokGateway;
use App\Domain\Orders\Mappers\ShopifyOrderMapper;
use App\Domain\Orders\Mappers\TiktokOrderMapper;
use App\Domain\Orders\OrderIntake;
use App\Domain\Sync\ChannelInventoryEvents;

/** Topic -> handler. Topics nobody handles are acknowledged and kept in the inbox for audit. */
final class InboxRouter
{
    public function __construct(
        private readonly OrderIntake $orders,
        private readonly ChannelInventoryEvents $inventory,
        private readonly TiktokGateway $tiktok,
    ) {}

    /** @param array<string, mixed> $payload */
    public function route(string $topic, array $payload): void
    {
        match ($topic) {
            'orders/create', 'orders/updated', 'orders/cancelled', 'orders/fulfilled', 'orders/paid' => $this->orders->apply(ShopifyOrderMapper::fromWebhook($payload)),
            'inventory_levels/update' => $this->inventory->shopifyLevelUpdated($payload),
            // TikTok order webhooks carry only id and status: fetch the order for its lines and update time.
            'tiktok:1', 'tiktok:11' => $this->tiktokOrder((string) $payload['data']['order_id']),
            'tiktok:71' => $this->inventory->tiktokInventoryChanged($payload['data']),
            default => null,
        };
    }

    private function tiktokOrder(string $orderId): void
    {
        foreach ($this->tiktok->orderDetails([$orderId]) as $order) {
            $this->orders->apply(TiktokOrderMapper::fromOrderDetail($order));
        }
    }
}
