<?php

use App\Domain\Channels\AmazonGateway;
use App\Domain\Channels\PushOutcome;
use App\Domain\Channels\ShopifyGateway;
use App\Domain\Channels\Signatures;
use App\Domain\Channels\TiktokGateway;
use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\RateLimit\TokenBucket;
use App\Models\Channel;
use App\Models\ChannelListing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

beforeEach(fn () => Redis::flushdb());   // tests use Redis DB 5 only

function listing(string $channel, array $attrs = []): ChannelListing
{
    return ChannelListing::factory()->create(['channel_id' => Channel::factory()->create(['code' => $channel])->id] + $attrs);
}

describe('Shopify', function () {
    beforeEach(fn () => $this->listing = listing('shopify', [
        'external_variant_id' => 'gid://shopify/InventoryItem/30322695', 'external_location_id' => 'gid://shopify/Location/124656943',
        'last_known_channel_qty' => 12,
    ]));

    it('sets available with compare-and-swap and an idempotency key, and follows the cost the server reports', function () {
        Http::fake(['*/admin/api/2026-10/graphql.json' => Http::response([
            'data' => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['changes' => [['name' => 'available', 'delta' => -2, 'quantityAfterChange' => 10]]], 'userErrors' => []]],
            'extensions' => ['cost' => ['requestedQueryCost' => 10, 'actualQueryCost' => 10, 'throttleStatus' => ['maximumAvailable' => 2000, 'currentlyAvailable' => 1700, 'restoreRate' => 100]]],
        ])]);

        $result = app(ShopifyGateway::class)->setQuantity($this->listing, 10, 'push-1-v7');

        expect($result->outcome)->toBe(PushOutcome::Applied);
        Http::assertSent(function (Request $r) {
            $q = $r->data();
            $qty = $q['variables']['input']['quantities'][0];

            return $r->hasHeader('X-Shopify-Access-Token')
                && str_contains($q['query'], '@idempotent(key: $idempotencyKey)')
                && $q['variables']['idempotencyKey'] === 'push-1-v7'
                && $q['variables']['input']['name'] === 'available'
                && $qty === ['inventoryItemId' => 'gid://shopify/InventoryItem/30322695', 'locationId' => 'gid://shopify/Location/124656943', 'quantity' => 10, 'changeFromQuantity' => 12];
        });
        expect((new TokenBucket('shopify:points', 2000, 100))->level())->toBeLessThan(1710);
    });

    it('reports a stale compare-and-swap with the value the channel now has', function () {
        Http::fakeSequence('*/admin/api/2026-10/graphql.json')
            ->push(['data' => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => null,
                'userErrors' => [['code' => 'CHANGE_FROM_QUANTITY_STALE', 'field' => ['input', 'quantities', '0'], 'message' => 'stale']]]]])
            ->push(['data' => ['inventoryItem' => ['inventoryLevel' => ['quantities' => [['name' => 'available', 'quantity' => 15]]]]]]);

        $result = app(ShopifyGateway::class)->setQuantity($this->listing, 10, 'push-1-v8');

        expect($result->outcome)->toBe(PushOutcome::Stale)->and($result->channelQuantity)->toBe(15);
    });

    it('waits instead of failing when Shopify says THROTTLED', function () {
        Http::fake(['*' => Http::response(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]],
            'extensions' => ['cost' => ['requestedQueryCost' => 10, 'actualQueryCost' => null, 'throttleStatus' => ['maximumAvailable' => 2000, 'currentlyAvailable' => 3, 'restoreRate' => 100]]]])]);

        app(ShopifyGateway::class)->setQuantity($this->listing, 10, 'push-1-v9');
    })->throws(Throttled::class);
});

describe('TikTok Shop', function () {
    beforeEach(fn () => $this->listing = listing('tiktok', [
        'external_product_id' => '1729382561353664372', 'external_variant_id' => '1729592969712207013', 'external_location_id' => '7068517275539719942',
    ]));

    it('posts a signed INCREMENTAL inventory update with the access token header', function () {
        Http::fake(['*' => Http::response(['code' => 0, 'message' => 'Success', 'request_id' => 'r1', 'data' => (object) []])]);

        expect(app(TiktokGateway::class)->setQuantity($this->listing, 7, 'k')->outcome)->toBe(PushOutcome::Applied);
        Http::assertSent(function (Request $r) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);
            $path = parse_url($r->url(), PHP_URL_PATH);
            $expected = Signatures::tiktokRequestSign('/product/202309/products/1729382561353664372/inventory/update', $q, $r->body(), 'local_app_secret');

            return str_ends_with($path, '/product/202309/products/1729382561353664372/inventory/update')
                && $r->header('x-tts-access-token')[0] === 'TTP_local_only'
                && $q['sign'] === $expected && isset($q['app_key'], $q['timestamp'], $q['shop_cipher'])
                && $r->data() === ['skus' => [['id' => '1729592969712207013', 'inventory' => [['warehouse_id' => '7068517275539719942', 'quantity' => 7]]]],
                    'sku_warehouse_stock_update_mode' => 'INCREMENTAL'];
        });
    });

    it('treats code 0 with a per-SKU error as rejected, not applied', function () {
        Http::fake(['*' => Http::response(['code' => 0, 'message' => 'Success', 'data' => ['errors' => [['code' => 12052990, 'message' => 'Batch update inventory error.',
            'detail' => ['sku_id' => '1729592969712207013', 'extra_errors' => [['warehouse_id' => '7068517275539719942', 'code' => 12052097, 'message' => 'The warehouse does not exist']]]]]]])]);

        $result = app(TiktokGateway::class)->setQuantity($this->listing, 7, 'k');

        expect($result->outcome)->toBe(PushOutcome::Rejected)->and($result->reason)->toContain('The warehouse does not exist');
    });

    it('waits on a throttle code or HTTP 429', function (int $status, array $body) {
        Http::fake(['*' => Http::response($body, $status)]);
        app(TiktokGateway::class)->setQuantity($this->listing, 7, 'k');
    })->with([
        'HTTP 429' => [429, ['code' => 0]],
        'throttle code' => [200, ['code' => 36009004, 'message' => 'too many requests']],
    ])->throws(Throttled::class);
});

describe('Amazon', function () {
    beforeEach(fn () => $this->listing = listing('amazon', ['external_variant_id' => 'MUG-BLK-01', 'product_type' => 'PRODUCT']));

    it('gets an LWA token, then replaces fulfillment_availability for the DEFAULT channel', function () {
        Http::fake([
            '*/auth/o2/token' => Http::response(['access_token' => 'Atza|tok', 'token_type' => 'bearer', 'expires_in' => 3600]),
            '*/listings/2021-08-01/items/*' => Http::response(['sku' => 'MUG-BLK-01', 'status' => 'ACCEPTED', 'submissionId' => 's1', 'issues' => []]),
        ]);

        expect(app(AmazonGateway::class)->setQuantity($this->listing, 4, 'k')->outcome)->toBe(PushOutcome::Applied);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/auth/o2/token') && $r['grant_type'] === 'refresh_token');
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/listings/2021-08-01/items/A1LOCALSELLER/MUG-BLK-01?marketplaceIds=ATVPDKIKX0DER')
            && $r->header('x-amz-access-token')[0] === 'Atza|tok'
            && $r->data() === ['productType' => 'PRODUCT', 'patches' => [['op' => 'replace', 'path' => '/attributes/fulfillment_availability',
                'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => 4]]]]]);
    });

    it('reports INVALID submissions as rejected with the issue', function () {
        Http::fake(['*/auth/o2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*' => Http::response(['sku' => 'MUG-BLK-01', 'status' => 'INVALID', 'issues' => [['code' => '90220', 'message' => 'quantity is required', 'severity' => 'ERROR']]])]);

        $r = app(AmazonGateway::class)->setQuantity($this->listing, 4, 'k');
        expect($r->outcome)->toBe(PushOutcome::Rejected)->and($r->reason)->toContain('quantity is required');
    });

    it('waits when Amazon answers 429', function () {
        Http::fake(['*/auth/o2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*' => Http::response(['errors' => [['code' => 'QuotaExceeded']]], 429)]);
        app(AmazonGateway::class)->setQuantity($this->listing, 4, 'k');
    })->throws(Throttled::class);

    it('never sends more than the usage plan allows: the 6th push in a burst waits locally', function () {
        Http::fake(['*/auth/o2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*' => Http::response(['status' => 'ACCEPTED', 'issues' => []])]);
        $gw = app(AmazonGateway::class);
        foreach (range(1, 5) as $_) {
            $gw->setQuantity($this->listing, 4, 'k');
        }
        expect(fn () => $gw->setQuantity($this->listing, 4, 'k'))->toThrow(Throttled::class);
        Http::assertSentCount(6);   // 1 token + 5 patches; the 6th patch never left
    });
});
