<?php

use App\Domain\Inventory\Allocation;

it('publishes available stock minus the channel buffer, scaled by its share', function (int $available, int $buffer, int $pct, int $expected) {
    expect(Allocation::published($available, $buffer, $pct))->toBe($expected);
})->with([
    'full share, no buffer' => [40, 0, 100, 40],
    'buffer held back' => [40, 5, 100, 35],
    'half the stock to this channel' => [40, 0, 50, 20],
    'rounds down, never promises a unit we do not have' => [9, 0, 50, 4],
    'buffer bigger than stock' => [3, 5, 100, 0],
    'nothing left' => [0, 0, 100, 0],
    'channel switched to 0%' => [40, 0, 0, 0],
]);
