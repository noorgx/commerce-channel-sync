<?php

use App\Domain\Orders\ChannelOrderData;
use App\Domain\Orders\OrderIntake;
use App\Domain\Orders\OrderLineData;
use App\Domain\Orders\OrderState;
use App\Models\Channel;
use App\Models\ChannelOrder;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->channel = Channel::factory()->create(['code' => 'tiktok']);
    $this->mug = Variant::factory()->create(['sku' => 'MUG-BLK']);
    StockLevel::create(['variant_id' => $this->mug->id, 'on_hand' => 5]);
    $this->intake = app(OrderIntake::class);
});

function order(string $id, OrderState $state, int $qty = 2, string $at = '2026-12-15 10:00:00', string $sku = 'MUG-BLK'): ChannelOrderData
{
    return new ChannelOrderData('tiktok', $id, $state, strtoupper($state->value), Carbon::parse($at), [new OrderLineData($sku, $qty)]);
}

it('reserves stock for a new order', function () {
    $this->intake->apply(order('A1', OrderState::Reserved));

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(2)
        ->and(ChannelOrder::where('external_id', 'A1')->first()->state)->toBe('reserved');
});

it('applies the same order twice only once', function () {
    $this->intake->apply(order('A1', OrderState::Reserved));
    $this->intake->apply(order('A1', OrderState::Reserved));

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(2)->and(ChannelOrder::count())->toBe(1);
});

it('releases exactly what was reserved when the order is cancelled', function () {
    $this->intake->apply(order('A1', OrderState::Reserved));
    $this->intake->apply(order('A1', OrderState::Cancelled, at: '2026-12-15 10:05:00'));

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(0);
});

it('deducts stock when the order ships, even if the first event it sees is the shipped one', function () {
    $this->intake->apply(order('A1', OrderState::Shipped));

    $level = StockLevel::find($this->mug->id);
    expect([$level->on_hand, $level->reserved])->toBe([3, 0]);
});

it('ignores an older status that arrives late', function () {
    $this->intake->apply(order('A1', OrderState::Reserved, at: '2026-12-15 10:00:00'));
    $this->intake->apply(order('A1', OrderState::Cancelled, at: '2026-12-15 10:05:00'));
    $this->intake->apply(order('A1', OrderState::Reserved, at: '2026-12-15 10:01:00'));   // delayed delivery of an old event

    expect(StockLevel::find($this->mug->id)->reserved)->toBe(0)
        ->and(ChannelOrder::first()->state)->toBe('cancelled');
});

it('does not reopen a cancelled or shipped order', function () {
    $this->intake->apply(order('A1', OrderState::Shipped));
    $this->intake->apply(order('A1', OrderState::Cancelled, at: '2026-12-15 11:00:00'));

    $level = StockLevel::find($this->mug->id);
    expect([$level->on_hand, $level->reserved])->toBe([3, 0])->and(ChannelOrder::first()->state)->toBe('shipped');
});

it('flags an oversold order and reserves what was left', function () {
    $this->intake->apply(order('A1', OrderState::Reserved, qty: 4));
    $this->intake->apply(order('A2', OrderState::Reserved, qty: 3));

    $a2 = ChannelOrder::where('external_id', 'A2')->first();
    expect($a2->oversold)->toBeTrue()
        ->and($a2->lines()->first()->reserved_quantity)->toBe(1)
        ->and(StockLevel::find($this->mug->id)->reserved)->toBe(5)
        ->and(DB::table('sync_events')->where('kind', 'oversold')->count())->toBe(1);
});

it('keeps an order line for a SKU it does not know, without touching stock', function () {
    $this->intake->apply(order('A1', OrderState::Reserved, sku: 'UNKNOWN-1'));

    expect(ChannelOrder::first()->lines()->first()->variant_id)->toBeNull()
        ->and(DB::table('sync_events')->where('kind', 'unknown_sku')->count())->toBe(1);
});
