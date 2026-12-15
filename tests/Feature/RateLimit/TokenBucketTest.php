<?php

use App\Domain\Sync\RateLimit\TokenBucket;
use Illuminate\Support\Facades\Redis;

beforeEach(fn () => Redis::del('ratelimit:test:bucket'));

it('grants the burst, then refuses with the wait until a token refills', function () {
    $bucket = new TokenBucket('test:bucket', capacity: 5, refillPerSecond: 5);   // Amazon patchListingsItem: 5 rps, burst 5

    $granted = collect(range(1, 5))->map(fn () => $bucket->take())->filter(fn ($wait) => $wait === 0)->count();
    $wait = $bucket->take();

    expect($granted)->toBe(5)
        ->and($wait)->toBeGreaterThan(0)->toBeLessThanOrEqual(200);   // one token at 5/s is at most 200 ms away
});

it('refills over time at the configured rate', function () {
    $bucket = new TokenBucket('test:bucket', capacity: 2, refillPerSecond: 10);
    $bucket->take();
    $bucket->take();
    expect($bucket->take())->toBeGreaterThan(0);

    usleep(250_000);   // 2.5 tokens worth at 10/s, capped at 2

    expect($bucket->take())->toBe(0)->and($bucket->take())->toBe(0);
});

it('takes Shopify query cost in points and follows the level the server reports', function () {
    $bucket = new TokenBucket('test:bucket', capacity: 2000, refillPerSecond: 100);   // standard plan

    expect($bucket->take(1000))->toBe(0);          // largest single query
    $bucket->setAvailable(1954);                   // response said: currentlyAvailable 1954
    expect($bucket->level())->toBeGreaterThanOrEqual(1954)->toBeLessThan(1960);

    $bucket->setAvailable(50);                     // another app instance drained the bucket
    expect($bucket->take(101))->toBeGreaterThan(400);   // 51 points short at 100/s: about half a second
});

it('refuses a cost that can never fit', function () {
    (new TokenBucket('test:bucket', capacity: 10, refillPerSecond: 1))->take(11);
})->throws(InvalidArgumentException::class);

it('never grants more than the bucket holds', function () {   // real concurrency is covered by the k6 run against the simulator
    $bucket = new TokenBucket('test:bucket', capacity: 20, refillPerSecond: 0.001);   // effectively no refill
    $granted = 0;
    foreach (range(1, 200) as $_) {
        $granted += $bucket->take() === 0 ? 1 : 0;
    }
    expect($granted)->toBe(20);
});
