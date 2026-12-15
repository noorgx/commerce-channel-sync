<?php

use App\Domain\Inventory\StockLedger;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\StockLevel;
use App\Models\Variant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function variantWithStock(int $onHand, int $reserved = 0): Variant
{
    $variant = Variant::factory()->create();
    StockLevel::create(['variant_id' => $variant->id, 'on_hand' => $onHand, 'reserved' => $reserved]);

    return $variant;
}

it('reserves what is there and reports a shortfall instead of overselling', function () {
    $v = variantWithStock(3);
    $ledger = app(StockLedger::class);

    expect($ledger->reserve($v->id, 2, 'shopify:1001'))->toBe(2)
        ->and($ledger->reserve($v->id, 2, 'tiktok:2001'))->toBe(1)     // only one unit left
        ->and($ledger->reserve($v->id, 1, 'amazon:3001'))->toBe(0);

    $level = StockLevel::find($v->id);
    expect($level->on_hand)->toBe(3)->and($level->reserved)->toBe(3);
});

it('releases on cancel and deducts on ship, keeping a move for each change', function () {
    $v = variantWithStock(10);
    $ledger = app(StockLedger::class);
    $ledger->reserve($v->id, 4, 'o1');
    $ledger->release($v->id, 1, 'o1');
    $ledger->ship($v->id, 3, 'o1');

    $level = StockLevel::find($v->id);
    expect([$level->on_hand, $level->reserved])->toBe([7, 0])
        ->and(DB::table('stock_moves')->where('variant_id', $v->id)->pluck('reason')->all())->toBe(['reserve', 'release', 'ship']);
});

it('bumps the version and marks every listing of the SKU as owing a push', function () {
    $v = variantWithStock(10);
    $listings = Channel::factory()->count(3)->sequence(['code' => 'shopify'], ['code' => 'tiktok'], ['code' => 'amazon'])->create()
        ->map(fn ($c) => ChannelListing::factory()->create(['channel_id' => $c->id, 'variant_id' => $v->id]));

    app(StockLedger::class)->reserve($v->id, 1, 'o1');

    $version = StockLevel::find($v->id)->version;
    expect($version)->toBe(1);
    $listings->each(fn ($l) => expect($l->fresh()->dirty_version)->toBe($version));
});

it('never lets the database hold more reserved than on hand', function () {
    $v = variantWithStock(1);
    DB::table('stock_levels')->where('variant_id', $v->id)->update(['reserved' => 2]);
})->throws(QueryException::class);

it('sets stock from a count and keeps reservations', function () {
    $v = variantWithStock(10, 4);
    app(StockLedger::class)->setOnHand($v->id, 25, 'cycle-count');

    $level = StockLevel::find($v->id);
    expect([$level->on_hand, $level->reserved])->toBe([25, 4]);
});

it('refuses a count below what is already reserved', function () {
    $v = variantWithStock(10, 4);
    app(StockLedger::class)->setOnHand($v->id, 3, 'cycle-count');
})->throws(DomainException::class);
