<?php

use App\Jobs\FetchTiktokOrders;
use App\Jobs\ProcessInbox;
use App\Models\Channel;
use App\Models\ChannelOrder;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->tiktok = Channel::factory()->create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
    $mug = Variant::factory()->create(['sku' => 'MUG-BLK']);
    StockLevel::create(['variant_id' => $mug->id, 'on_hand' => 500]);
});

function tiktokDelivery(string $orderId): int
{
    return DB::table('inbox')->insertGetId(['channel_id' => Channel::where('code', 'tiktok')->value('id'), 'delivery_id' => "n-{$orderId}",
        'topic' => 'tiktok:1', 'payload' => json_encode(['type' => 1, 'data' => ['order_id' => $orderId, 'order_status' => 'AWAITING_SHIPMENT']])]);
}

it('does not fetch inline: an order webhook queues one coalescing batch fetch', function () {
    Queue::fake();
    $id = tiktokDelivery('1001');

    (new ProcessInbox($id))->handle(app(App\Domain\Inbound\InboxRouter::class));

    Queue::assertPushed(FetchTiktokOrders::class, 1);
    expect(DB::table('inbox')->where('id', $id)->value('processed_at'))->toBeNull();   // done only when its order is applied
});

it('fetches up to 50 waiting orders in one Get Order Detail call and marks their deliveries processed', function () {
    $ids = array_map(fn ($i) => (string) (2000 + $i), range(1, 60));
    foreach ($ids as $orderId) {
        tiktokDelivery($orderId);
    }
    Http::fake(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $q);
        $orders = array_map(fn ($id) => ['id' => $id, 'status' => 'AWAITING_SHIPMENT', 'update_time' => 1765792800,
            'line_items' => [['id' => "{$id}-1", 'seller_sku' => 'MUG-BLK']]], explode(',', $q['ids']));

        return Http::response(['code' => 0, 'data' => ['orders' => $orders]]);
    });

    (new FetchTiktokOrders)->handle(app(App\Domain\Channels\TiktokGateway::class), app(App\Domain\Orders\OrderIntake::class));
    (new FetchTiktokOrders)->handle(app(App\Domain\Channels\TiktokGateway::class), app(App\Domain\Orders\OrderIntake::class));

    Http::assertSentCount(2);                                  // 60 orders: 50 + 10, not 60 calls
    expect(ChannelOrder::count())->toBe(60)
        ->and(DB::table('inbox')->whereNull('processed_at')->count())->toBe(0);
});

it('leaves a delivery for later when its order is not returned yet', function () {
    tiktokDelivery('3001');
    tiktokDelivery('3002');
    Http::fake(['*' => Http::response(['code' => 0, 'data' => ['orders' => [['id' => '3001', 'status' => 'UNPAID', 'update_time' => 1765792800,
        'line_items' => [['id' => 'a', 'seller_sku' => 'MUG-BLK']]]]]])]);

    (new FetchTiktokOrders)->handle(app(App\Domain\Channels\TiktokGateway::class), app(App\Domain\Orders\OrderIntake::class));

    expect(DB::table('inbox')->whereNull('processed_at')->pluck('delivery_id')->all())->toBe(['n-3002']);
});
