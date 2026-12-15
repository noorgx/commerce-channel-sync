<?php

use App\Jobs\ProcessInbox;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->mug = Variant::factory()->create(['sku' => 'MUG-BLK']);
    StockLevel::create(['variant_id' => $this->mug->id, 'on_hand' => 10]);
    foreach (['shopify', 'tiktok', 'amazon'] as $code) {
        Channel::factory()->create(['code' => $code, 'name' => ucfirst($code)]);
    }
});

function inbox(string $channel, string $topic, array $payload): int
{
    return DB::table('inbox')->insertGetId(['channel_id' => Channel::where('code', $channel)->value('id'), 'delivery_id' => uniqid(),
        'topic' => $topic, 'payload' => json_encode($payload)]);
}

it('turns a Shopify orders/create delivery into a reserved order', function () {
    $id = inbox('shopify', 'orders/create', ['id' => 1001, 'updated_at' => '2026-12-15T10:00:00Z', 'cancelled_at' => null,
        'fulfillment_status' => null, 'financial_status' => 'paid', 'line_items' => [['sku' => 'MUG-BLK', 'quantity' => 2]]]);

    (new ProcessInbox($id))->handle(app(App\Domain\Inbound\InboxRouter::class));

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(2)
        ->and(DB::table('inbox')->where('id', $id)->value('processed_at'))->not->toBeNull();
});

it('fetches the TikTok order detail for an order status webhook, then applies it', function () {
    Http::fake(['*/order/202507/orders*' => Http::response(['code' => 0, 'data' => ['orders' => [[
        'id' => '576486316948490001', 'status' => 'AWAITING_SHIPMENT', 'update_time' => 1765792800,
        'line_items' => [['id' => '1', 'seller_sku' => 'MUG-BLK'], ['id' => '2', 'seller_sku' => 'MUG-BLK'], ['id' => '3', 'seller_sku' => 'MUG-BLK']]]]]])]);
    $id = inbox('tiktok', 'tiktok:1', ['type' => 1, 'data' => ['order_id' => '576486316948490001', 'order_status' => 'AWAITING_SHIPMENT']]);

    (new ProcessInbox($id))->handle(app(App\Domain\Inbound\InboxRouter::class));
    (new App\Jobs\FetchTiktokOrders)->handle(app(App\Domain\Channels\TiktokGateway::class), app(App\Domain\Orders\OrderIntake::class));

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(3)
        ->and(ChannelOrder::first()->channel_status)->toBe('AWAITING_SHIPMENT')
        ->and(DB::table('inbox')->where('id', $id)->value('processed_at'))->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/order/202507/orders?') && str_contains($r->url(), 'ids=576486316948490001'));
});

it('routes TikTok inventory events (type 71) to the conflict rules', function () {
    $listing = ChannelListing::factory()->create(['channel_id' => Channel::where('code', 'tiktok')->value('id'), 'variant_id' => $this->mug->id,
        'external_variant_id' => '555', 'last_pushed_qty' => 10, 'last_known_channel_qty' => 10]);
    Channel::where('code', 'tiktok')->update(['conflict_rule' => 'channel_adjusts_ledger']);
    $id = inbox('tiktok', 'tiktok:71', ['type' => 71, 'data' => ['event_id' => 'e', 'sku_id' => 555,
        'change_detail' => [['idempotency_key' => 'c', 'trigger_source' => 'manual_adjustment', 'available_quantity_delta' => -3]]]]);

    (new ProcessInbox($id))->handle(app(App\Domain\Inbound\InboxRouter::class));

    expect(StockLevel::find($this->mug->id)->on_hand)->toBe(7);
});

it('marks topics it does not handle as processed without doing anything', function () {
    $id = inbox('tiktok', 'tiktok:56', ['type' => 56, 'data' => []]);
    (new ProcessInbox($id))->handle(app(App\Domain\Inbound\InboxRouter::class));

    expect(DB::table('inbox')->where('id', $id)->value('processed_at'))->not->toBeNull();
});

it('does not process the same delivery twice', function () {
    $id = inbox('shopify', 'orders/create', ['id' => 1001, 'updated_at' => '2026-12-15T10:00:00Z', 'cancelled_at' => null,
        'fulfillment_status' => null, 'line_items' => [['sku' => 'MUG-BLK', 'quantity' => 2]]]);
    $router = app(App\Domain\Inbound\InboxRouter::class);
    (new ProcessInbox($id))->handle($router);
    DB::table('channel_orders')->delete();                 // even if the order row were gone, the inbox row says done
    (new ProcessInbox($id))->handle($router);

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(2);
});

it('polls Amazon searchOrders from the cursor, follows pages, and moves the cursor', function () {
    Channel::where('code', 'amazon')->update(['poll_cursor' => '2026-12-15 09:00:00']);
    $order = fn ($id, $at) => ['orderId' => $id, 'lastUpdatedTime' => $at, 'fulfillment' => ['fulfillmentStatus' => 'UNSHIPPED'],
        'orderItems' => [['quantityOrdered' => 1, 'product' => ['sellerSku' => 'MUG-BLK']]]];
    Http::fake([
        '*/auth/o2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
        '*/orders/2026-01-01/orders*paginationToken=p2*' => Http::response(['orders' => [$order('113-2', '2026-12-15T09:20:00Z')], 'pagination' => []]),
        '*/orders/2026-01-01/orders*' => Http::response(['orders' => [$order('113-1', '2026-12-15T09:10:00Z')], 'pagination' => ['nextToken' => 'p2']]),
    ]);

    $this->artisan('channels:poll-amazon')->assertSuccessful();

    expect(ChannelOrder::count())->toBe(2)->and(StockLevel::find($this->mug->id)->reserved)->toBe(2)
        ->and(Channel::where('code', 'amazon')->value('poll_cursor'))->toBe('2026-12-15 09:20:00');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'lastUpdatedAfter=2026-12-15T08%3A55%3A00Z')   // 5 min overlap: late writes are not missed
        && str_contains($r->url(), 'marketplaceIds=ATVPDKIKX0DER') && str_contains($r->url(), 'includedData=FULFILLMENT'));
});
