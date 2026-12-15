<?php

use App\Domain\Channels\ChannelGateway;
use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\PushResult;
use App\Domain\Orders\ChannelOrderData;
use App\Domain\Orders\OrderIntake;
use App\Domain\Orders\OrderLineData;
use App\Domain\Orders\OrderState;
use App\Domain\Sync\ChannelInventoryEvents;
use App\Domain\Sync\PushScheduler;
use App\Domain\Sync\StockPusher;
use App\Domain\Sync\SyncEvents;
use App\Jobs\VerifyChannelLevel;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->variant = Variant::factory()->create(['sku' => 'MUG-BLK']);
    StockLevel::create(['variant_id' => $this->variant->id, 'on_hand' => 20]);
    $this->shopify = Channel::factory()->create(['code' => 'shopify', 'name' => 'Shopify', 'conflict_rule' => 'channel_adjusts_ledger']);
    $this->tiktok = Channel::factory()->create(['code' => 'tiktok', 'name' => 'TikTok Shop', 'conflict_rule' => 'channel_adjusts_ledger']);
    $this->sListing = ChannelListing::factory()->create(['channel_id' => $this->shopify->id, 'variant_id' => $this->variant->id,
        'external_variant_id' => 'gid://shopify/InventoryItem/1', 'last_pushed_qty' => 20, 'last_known_channel_qty' => 20]);
    $this->tListing = ChannelListing::factory()->create(['channel_id' => $this->tiktok->id, 'variant_id' => $this->variant->id,
        'external_variant_id' => '1729507467923261408', 'last_pushed_qty' => 20, 'last_known_channel_qty' => 20]);
});

function shopifyOrder(string $id, OrderState $state, int $qty, string $at = '2026-12-15 10:00'): ChannelOrderData
{
    return new ChannelOrderData('shopify', $id, $state, 'x', Carbon::parse($at), [new OrderLineData('MUG-BLK', $qty)]);
}

it('expects the channel to have lowered its own stock for an order taken there, and to raise it back on cancel', function () {
    app(OrderIntake::class)->apply(shopifyOrder('1001', OrderState::Reserved, 3));
    expect($this->sListing->fresh()->pending_channel_delta)->toBe(-3)
        ->and($this->tListing->fresh()->pending_channel_delta)->toBe(0);       // TikTok did not see this order

    app(OrderIntake::class)->apply(shopifyOrder('1001', OrderState::Cancelled, 3, '2026-12-15 10:05'));
    expect($this->sListing->fresh()->pending_channel_delta)->toBe(0);
});

it('does not count a Shopify order as a manual edit when the compare-and-swap comes back stale', function () {
    $gateway = new class implements ChannelGateway
    {
        public array $expected = [];

        public function setQuantity(ChannelListing $l, int $q, string $k): PushResult
        {
            $this->expected[] = $l->expectedChannelQty();

            return $l->expectedChannelQty() === 17 ? PushResult::applied($q) : PushResult::stale(17);   // Shopify shows 20 - 3
        }

        public function currentQuantity(ChannelListing $l): ?int
        {
            return 17;
        }
    };
    app()->instance(GatewayRegistry::class, new GatewayRegistry(['shopify' => $gateway, 'tiktok' => $gateway]));

    app(OrderIntake::class)->apply(shopifyOrder('1001', OrderState::Reserved, 3));
    app(StockPusher::class)->push($this->sListing->id);

    expect($gateway->expected[0])->toBe(17)                                   // 20 last known - 3 taken by Shopify
        ->and(StockLevel::find($this->variant->id)->on_hand)->toBe(20)        // no phantom adjustment
        ->and(DB::table('sync_events')->where('kind', 'drift')->count())->toBe(0)
        ->and($this->sListing->fresh()->pending_channel_delta)->toBe(0);
});

it('applies a TikTok manual adjustment to the ledger and ignores order and echo changes', function () {
    $event = fn (string $source, int $delta) => ['event_id' => uniqid(), 'sku_id' => 1729507467923261408, 'quantity_snapshot_after_change' => ['total_available_quantity' => 24],
        'change_detail' => [['idempotency_key' => uniqid(), 'trigger_source' => $source, 'available_quantity_delta' => $delta]]];
    $events = app(ChannelInventoryEvents::class);

    $events->tiktokInventoryChanged($event('api_sync', -2));           // our own push coming back
    $events->tiktokInventoryChanged($event('order_created', -1));      // handled by the order webhook
    expect(StockLevel::find($this->variant->id)->on_hand)->toBe(20);

    $events->tiktokInventoryChanged($event('manual_adjustment', 4));   // seller added 4 in Seller Center
    expect(StockLevel::find($this->variant->id)->on_hand)->toBe(24)
        ->and(DB::table('sync_events')->where('kind', 'channel_edit')->count())->toBe(1);
});

it('ledger wins on TikTok: a manual edit there is overwritten with the ledger value', function () {
    $this->tiktok->update(['conflict_rule' => 'ledger_wins']);
    app(ChannelInventoryEvents::class)->tiktokInventoryChanged(['event_id' => 'e1', 'sku_id' => 1729507467923261408,
        'change_detail' => [['idempotency_key' => 'c1', 'trigger_source' => 'manual_adjustment', 'available_quantity_delta' => 4]]]);

    $l = $this->tListing->fresh();
    expect(StockLevel::find($this->variant->id)->on_hand)->toBe(20)
        ->and($l->dirty_version)->toBeGreaterThan($l->pushed_version)       // a push is owed
        ->and($l->last_known_channel_qty)->toBe(24);
});

it('treats a Shopify inventory webhook that matches what we expect as an echo', function () {
    app(ChannelInventoryEvents::class)->shopifyLevelUpdated(['inventory_item_id' => 1, 'available' => 20]);
    $l = $this->sListing->fresh();

    expect($l->dirty_version)->toBe($l->pushed_version);
});

it('schedules a settled verification when a Shopify inventory webhook does not match, instead of judging a snapshot', function () {
    Queue::fake();
    app(ChannelInventoryEvents::class)->shopifyLevelUpdated(['inventory_item_id' => 1, 'available' => 12]);

    Queue::assertPushed(VerifyChannelLevel::class, fn ($job) => $job->listingId === $this->sListing->id && $job->attempt === 1);
    expect(DB::table('sync_events')->where('kind', 'drift')->count())->toBe(0);
});

describe('settled verification', function () {
    beforeEach(function () {
        Queue::fake();
        $this->live = new class implements ChannelGateway
        {
            public ?int $value = 20;

            public function setQuantity(ChannelListing $l, int $q, string $k): PushResult
            {
                return PushResult::applied($q);
            }

            public function currentQuantity(ChannelListing $l): ?int
            {
                return $this->value;
            }
        };
        app()->instance(GatewayRegistry::class, new GatewayRegistry(['shopify' => $this->live]));
    });

    it('does nothing when the live value matches once things settle (an order was in flight)', function () {
        (new VerifyChannelLevel($this->sListing->id, 1))->handle(app(GatewayRegistry::class), app(SyncEvents::class), app(PushScheduler::class));

        expect(DB::table('sync_events')->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('checks a first mismatch again before calling it drift', function () {
        $this->live->value = 12;
        (new VerifyChannelLevel($this->sListing->id, 1))->handle(app(GatewayRegistry::class), app(SyncEvents::class), app(PushScheduler::class));

        expect(DB::table('sync_events')->count())->toBe(0);
        Queue::assertPushed(VerifyChannelLevel::class, fn ($j) => $j->attempt === 2);
    });

    it('records drift and puts the ledger value back when the mismatch persists', function () {
        $this->live->value = 12;
        (new VerifyChannelLevel($this->sListing->id, 2))->handle(app(GatewayRegistry::class), app(SyncEvents::class), app(PushScheduler::class));

        $l = $this->sListing->fresh();
        expect(DB::table('sync_events')->where('kind', 'drift')->value('message'))->toBe('Shopify shows 12, expected 20')
            ->and($l->last_known_channel_qty)->toBe(12)
            ->and($l->dirty_version)->toBeGreaterThan($l->pushed_version)
            ->and(StockLevel::find($this->variant->id)->on_hand)->toBe(20);   // Shopify edits are put back, never applied
    });

    it('waits while a push is still owed: that push reconciles with compare-and-swap', function () {
        $this->live->value = 12;
        $this->sListing->update(['dirty_version' => 3, 'pushed_version' => 2]);
        (new VerifyChannelLevel($this->sListing->id, 2))->handle(app(GatewayRegistry::class), app(SyncEvents::class), app(PushScheduler::class));

        expect(DB::table('sync_events')->count())->toBe(0);
        Queue::assertPushed(VerifyChannelLevel::class, fn ($j) => $j->attempt === 2);
    });
});

it('a verification waiting on the rate limit does not use up its tries, but gives up after a deadline', function () {
    // Found in the load run: the inbound workers allow 1 try, and each throttle release counted as one, so a
    // verification during a busy minute died with MaxAttemptsExceeded.
    $job = new VerifyChannelLevel(1);

    expect($job->tries)->toBe(0)
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->retryUntil()->greaterThan(now()->addMinutes(5)))->toBeTrue()
        ->and($job->retryUntil()->lessThan(now()->addMinutes(31)))->toBeTrue();
});
