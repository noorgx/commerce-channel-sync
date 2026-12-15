<?php

use App\Domain\Orders\Mappers\AmazonOrderMapper;
use App\Domain\Orders\Mappers\ShopifyOrderMapper;
use App\Domain\Orders\Mappers\TiktokOrderMapper;
use App\Domain\Orders\OrderState;

// Fixtures follow each provider's documented payloads: Shopify orders/* webhook, TikTok Get Order Detail 202507,
// Amazon searchOrders 2026-01-01.

function lines($data): array
{
    return array_map(fn ($l) => [$l->sku, $l->quantity], $data->lines);
}

it('maps a Shopify order webhook: SKU lines, paid is reserved, fulfilled is shipped, cancelled wins', function (array $patch, OrderState $state) {
    $payload = array_merge(['id' => 820982911946154508, 'name' => '#1001', 'updated_at' => '2026-12-15T10:00:00-05:00',
        'cancelled_at' => null, 'financial_status' => 'paid', 'fulfillment_status' => null,
        'line_items' => [['sku' => 'MUG-BLK', 'quantity' => 2], ['sku' => 'KETTLE-1', 'quantity' => 1], ['sku' => null, 'quantity' => 1]]], $patch);

    $data = ShopifyOrderMapper::fromWebhook($payload);

    expect($data->externalId)->toBe('820982911946154508')->and($data->state)->toBe($state)
        ->and(lines($data))->toBe([['MUG-BLK', 2], ['KETTLE-1', 1]])          // a line with no SKU is not stock we track
        ->and($data->updatedAt->toIso8601String())->toBe('2026-12-15T15:00:00+00:00');
})->with([
    'paid, unfulfilled' => [[], OrderState::Reserved],
    'pending payment still holds stock' => [['financial_status' => 'pending'], OrderState::Reserved],
    'partially fulfilled stays reserved' => [['fulfillment_status' => 'partial'], OrderState::Reserved],
    'fulfilled' => [['fulfillment_status' => 'fulfilled'], OrderState::Shipped],
    'cancelled' => [['cancelled_at' => '2026-12-15T11:00:00-05:00'], OrderState::Cancelled],
]);

it('maps a TikTok order: one unit per line item, bundles expanded, statuses to our states', function (string $status, OrderState $state) {
    $order = ['id' => '576461413038785752', 'status' => $status, 'update_time' => 1765792800, 'line_items' => [
        ['id' => '1', 'sku_id' => '2729382476852921560', 'seller_sku' => 'MUG-BLK'],
        ['id' => '2', 'sku_id' => '2729382476852921560', 'seller_sku' => 'MUG-BLK'],
        ['id' => '3', 'sku_id' => '9', 'seller_sku' => 'GIFT-BOX', 'combined_listing_skus' => [
            ['sku_id' => '11', 'sku_count' => 2, 'seller_sku' => 'BEANS-1KG'], ['sku_id' => '12', 'sku_count' => 1, 'seller_sku' => 'GRINDER']]],
    ]];

    $data = TiktokOrderMapper::fromOrderDetail($order);

    expect($data->state)->toBe($state)
        ->and(lines($data))->toBe([['MUG-BLK', 2], ['BEANS-1KG', 2], ['GRINDER', 1]])
        ->and($data->updatedAt->getTimestamp())->toBe(1765792800);
})->with([
    ['UNPAID', OrderState::Reserved],          // TikTok commits stock when the order is placed
    ['ON_HOLD', OrderState::Reserved],
    ['AWAITING_SHIPMENT', OrderState::Reserved],
    ['AWAITING_COLLECTION', OrderState::Reserved],
    ['IN_TRANSIT', OrderState::Shipped],
    ['DELIVERED', OrderState::Shipped],
    ['COMPLETED', OrderState::Shipped],
    ['CANCELLED', OrderState::Cancelled],
    ['CANCEL', OrderState::Cancelled],         // the webhook spelling
]);

it('maps an Amazon order from searchOrders', function (string $status, OrderState $state) {
    $order = ['orderId' => '113-0000000-0000001', 'lastUpdatedTime' => '2026-12-15T09:30:00Z',
        'fulfillment' => ['fulfillmentStatus' => $status, 'fulfilledBy' => 'MERCHANT'],
        'orderItems' => [['orderItemId' => 'a', 'quantityOrdered' => 3, 'product' => ['sellerSku' => 'MUG-BLK', 'asin' => 'B0TEST']]]];

    $data = AmazonOrderMapper::fromSearch($order);

    expect($data->externalId)->toBe('113-0000000-0000001')->and($data->state)->toBe($state)->and(lines($data))->toBe([['MUG-BLK', 3]]);
})->with([
    ['PENDING_AVAILABILITY', OrderState::Reserved],
    ['PENDING', OrderState::Reserved],
    ['UNSHIPPED', OrderState::Reserved],
    ['PARTIALLY_SHIPPED', OrderState::Reserved],
    ['SHIPPED', OrderState::Shipped],
    ['CANCELLED', OrderState::Cancelled],
    ['UNFULFILLABLE', OrderState::Cancelled],
]);

it('refuses a status it does not know instead of guessing', function () {
    AmazonOrderMapper::fromSearch(['orderId' => 'x', 'lastUpdatedTime' => '2026-12-15T09:30:00Z', 'fulfillment' => ['fulfillmentStatus' => 'TELEPORTED'], 'orderItems' => []]);
})->throws(UnexpectedValueException::class);
