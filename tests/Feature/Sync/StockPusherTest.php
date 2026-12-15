<?php

use App\Domain\Channels\ChannelGateway;
use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\PushResult;
use App\Domain\Sync\StockPusher;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;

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
    expect($this->gateway->calls)->toBe([[15, "listing{$this->listing->id}-v4", 18]])   // 20 - 3 reserved - 2 buffer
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

it('ledger wins: after a channel-side edit it records drift and puts the ledger value back', function () {
    $this->gateway->answers = [PushResult::stale(9)];      // someone set 9 in Shopify admin
    app(StockPusher::class)->push($this->listing->id);

    expect($this->gateway->calls)->toHaveCount(2)
        ->and($this->gateway->calls[1][2])->toBe(9)        // second try compares against the value Shopify has now
        ->and($this->listing->fresh()->last_known_channel_qty)->toBe(15)
        ->and(DB::table('sync_events')->where('kind', 'drift')->count())->toBe(1);
});

it('channel adjusts ledger: the edit made on the channel moves warehouse stock by the same amount', function () {
    $this->channel->update(['conflict_rule' => 'channel_adjusts_ledger']);
    $this->listing->update(['last_pushed_qty' => 18]);
    $this->gateway->answers = [PushResult::stale(13)];     // 5 units removed on the channel (damaged stock)
    app(StockPusher::class)->push($this->listing->id);

    expect(StockLevel::find($this->variant->id)->on_hand)->toBe(15)
        ->and(DB::table('stock_moves')->where('reason', 'channel_adjust')->value('delta_on_hand'))->toBe(-5);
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
