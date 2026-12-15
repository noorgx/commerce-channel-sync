<?php

use App\Domain\Sync\Metrics;
use App\Models\Channel;
use Illuminate\Support\Facades\Redis;

it('exposes state, counters and the propagation histogram in Prometheus text format', function () {
    Redis::flushdb();
    Channel::factory()->create(['code' => 'shopify']);
    Metrics::count('sync_pushes_total', ['channel' => 'shopify', 'outcome' => 'applied'], 3);
    Metrics::lag('shopify', 0.8);
    Metrics::lag('shopify', 7);

    $response = $this->get('/metrics')->assertOk();
    $body = $response->getContent();

    expect($response->headers->get('Content-Type'))->toStartWith('text/plain; version=0.0.4');

    expect($body)->toContain('sync_pushes_owed{channel="shopify"} 0')
        ->toContain('sync_pushes_total{channel="shopify",outcome="applied"} 3')
        ->toContain('sync_propagation_seconds_bucket{channel="shopify",le="1"} 1')
        ->toContain('sync_propagation_seconds_bucket{channel="shopify",le="10"} 2')
        ->toContain('sync_propagation_seconds_count{channel="shopify"} 2')
        ->toContain('sync_inbox_waiting 0');
});
