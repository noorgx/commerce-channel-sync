<?php

use App\Domain\Channels\ChannelGateway;
use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\PushResult;
use App\Domain\Inventory\StockLedger;
use App\Domain\Sync\Metrics;
use App\Domain\Sync\PushScheduler;
use App\Domain\Sync\StockPusher;
use App\Jobs\PushStock;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Records every call; answers from a queue of results (default: applied). */
class FakeGateway implements ChannelGateway
{
    public array $calls = [];

    public array $answers = [];

    public ?int $current = null;

    public function setQuantity(ChannelListing $listing, int $quantity, string $idempotencyKey): PushResult
    {
        $this->calls[] = [$quantity, $idempotencyKey, $listing->last_known_channel_qty];

        return array_shift($this->answers) ?? PushResult::applied($quantity);
    }

    public function currentQuantity(ChannelListing $listing): ?int
    {
        return $this->current;
    }
}

beforeEach(function () {
    $this->gateway = new FakeGateway;
    app()->instance(GatewayRegistry::class, new GatewayRegistry(['shopify' => $this->gateway]));
    $this->channel = Channel::factory()->create(['code' => 'shopify', 'buffer' => 2]);
    $this->variant = Variant::factory()->create();
    StockLevel::create(['variant_id' => $this->variant->id, 'on_hand' => 20, 'reserved' => 3, 'version' => 4]);
    $this->listing = ChannelListing::factory()->create(['channel_id' => $this->channel->id, 'variant_id' => $this->variant->id,
        'dirty_version' => 4, 'pushed_version' => 0, 'last_known_channel_qty' => 18]);
});

it('pushes available minus the buffer, keyed by listing and stock version, and records what it sent', function () {
    app(StockPusher::class)->push($this->listing->id);

    $l = $this->listing->fresh();
    expect($this->gateway->calls)->toBe([[15, "listing{$this->listing->id}-v4-from18", 18]])   // 20 - 3 reserved - 2 buffer; key names the value replaced
        ->and([$l->last_pushed_qty, $l->last_known_channel_qty, $l->pushed_version])->toBe([15, 15, 4]);
});

it('does nothing when no push is owed', function () {
    $this->listing->update(['pushed_version' => 4]);
    app(StockPusher::class)->push($this->listing->id);

    expect($this->gateway->calls)->toBe([]);
});

it('skips the API call when the channel already shows the right number', function () {
    $this->listing->update(['last_pushed_qty' => 15, 'last_known_channel_qty' => 15, 'pushed_version' => 3]);
    app(StockPusher::class)->push($this->listing->id);

    expect($this->gateway->calls)->toBe([])->and($this->listing->fresh()->pushed_version)->toBe(4);
});

it('a stale compare-and-swap is retried against the value the channel has now, and is not called drift', function () {
    // Shopify lowers its stock as soon as an order is placed, before its order webhook reaches us: a stale CAS is
    // usually an order in flight, not a person's edit. It is retried and counted, never logged as drift.
    $this->gateway->answers = [PushResult::stale(9)];
    app(StockPusher::class)->push($this->listing->id);

    expect($this->gateway->calls)->toHaveCount(2)
        ->and($this->gateway->calls[1][2])->toBe(9)        // second try compares against the value Shopify has now
        ->and($this->listing->fresh()->last_known_channel_qty)->toBe(15)
        ->and(DB::table('sync_events')->where('kind', 'drift')->count())->toBe(0);
});

it('never moves warehouse stock from a stale compare-and-swap, whatever the channel rule', function () {
    $this->channel->update(['conflict_rule' => 'channel_adjusts_ledger']);
    $this->gateway->answers = [PushResult::stale(13)];     // could be an order in flight: no cause is given
    app(StockPusher::class)->push($this->listing->id);

    expect(StockLevel::find($this->variant->id)->on_hand)->toBe(20)
        ->and(DB::table('stock_moves')->where('reason', 'channel_adjust')->count())->toBe(0);
});

it('records a rejected push and does not retry the same version forever', function () {
    $this->gateway->answers = [PushResult::rejected('The warehouse does not exist')];
    app(StockPusher::class)->push($this->listing->id);

    expect($this->listing->fresh()->pushed_version)->toBe(4)
        ->and(DB::table('sync_events')->where('kind', 'push_rejected')->value('message'))->toContain('The warehouse does not exist');
});

it('never moves pushed_version backwards when an older job finishes last', function () {
    $this->listing->update(['pushed_version' => 9]);       // a newer push already went out
    DB::table('channel_listings')->where('id', $this->listing->id)->update(['dirty_version' => 10]);
    StockLevel::where('variant_id', $this->variant->id)->update(['version' => 10]);
    app(StockPusher::class)->push($this->listing->id);

    expect($this->listing->fresh()->pushed_version)->toBe(10);
});

it('uses a new idempotency key for a new attempt at the same stock version, so a provider replay cannot swallow it', function () {
    // A push at v4 went out earlier (key ...-v4-from18). Then someone edited the channel; the forced push at the
    // same version must not reuse that key, or the provider returns the cached answer and changes nothing.
    app(StockPusher::class)->push($this->listing->id);
    $this->listing->update(['last_known_channel_qty' => 9, 'last_pushed_qty' => null, 'pushed_version' => 3]);
    app(StockPusher::class)->push($this->listing->id);

    expect(array_column($this->gateway->calls, 1))->toBe(["listing{$this->listing->id}-v4-from18", "listing{$this->listing->id}-v4-from9"]);
});

it('runs one push per listing at a time (a second worker waits instead of double counting)', function () {
    $middleware = (new PushStock($this->listing->id))->middleware();

    expect($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe((string) $this->listing->id);
});

it('a forced push of a SKU whose stock never changed (version 0) settles, instead of staying owed forever', function () {
    StockLevel::where('variant_id', $this->variant->id)->update(['version' => 0]);
    $this->listing->update(['dirty_version' => 0, 'pushed_version' => 0]);
    app(PushScheduler::class)->force($this->listing->id);   // first connection of a channel

    app(StockPusher::class)->push($this->listing->id);

    $l = $this->listing->fresh();
    expect($l->pushed_version)->toBeGreaterThanOrEqual($l->dirty_version);
});

it('a stock change after a forced push of a version-0 SKU is still owed to the channel', function () {
    // Found by running e2e after the load script: a forced push invented version 1 for a SKU at version 0, so the
    // first real change (to version 1) looked already pushed and the channel kept the old number.
    StockLevel::where('variant_id', $this->variant->id)->update(['version' => 0]);
    $this->listing->update(['dirty_version' => 0, 'pushed_version' => 0]);
    app(PushScheduler::class)->force($this->listing->id);
    app(StockPusher::class)->push($this->listing->id);

    app(StockLedger::class)->reserve($this->variant->id, 2, 'test:order');

    $l = $this->listing->fresh();
    expect($l->dirty_version)->toBeGreaterThan($l->pushed_version);
});

it('records propagation lag only for pushes caused by a stock change, not for forced resyncs', function () {
    Redis::flushdb();
    $this->listing->update(['pushed_version' => 4]);          // already current
    app(PushScheduler::class)->force($this->listing->id);
    app(StockPusher::class)->push($this->listing->id);

    expect(Metrics::lagHistogram()['buckets'])->toBe([]);
});
