<?php

use App\Jobs\ProcessInbox;
use App\Models\Channel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Channel::factory()->create(['code' => 'shopify']);
    Channel::factory()->create(['code' => 'tiktok']);
});

function shopifyPost(string $body, array $headers = [])
{
    $sig = base64_encode(hash_hmac('sha256', $body, config('channels.shopify.webhook_secret'), true));

    return test()->call('POST', '/webhooks/shopify', [], [], [], array_merge([
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_SHOPIFY_HMAC_SHA256' => $sig, 'HTTP_X_SHOPIFY_TOPIC' => 'orders/create',
        'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'b54557e4-bdd9-4b37-8a5f-bf7d70bcd043', 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'demo.myshopify.com',
    ], $headers), $body);
}

function tiktokPost(string $body, ?string $sig = null)
{
    $sig ??= hash_hmac('sha256', config('channels.tiktok.app_key').$body, config('channels.tiktok.app_secret'));

    return test()->call('POST', '/webhooks/tiktok', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $sig], $body);
}

it('stores a signed Shopify webhook once and queues it', function () {
    $body = '{"id":820982911946154508,"line_items":[]}';

    shopifyPost($body)->assertOk();
    shopifyPost($body)->assertOk();                       // Shopify retries with the same X-Shopify-Webhook-Id

    expect(DB::table('inbox')->count())->toBe(1)->and(DB::table('inbox')->value('topic'))->toBe('orders/create');
    Queue::assertPushed(ProcessInbox::class, 1);
});

it('refuses a Shopify webhook whose signature does not match the raw body', function () {
    shopifyPost('{"id":1}', ['HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode('forged')])->assertUnauthorized();

    expect(DB::table('inbox')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('stores a signed TikTok webhook once, keyed by tts_notification_id', function () {
    $body = '{"type":1,"tts_notification_id":"7327112393057371910","shop_id":"7494049642642441621","timestamp":1644412885,"data":{"order_id":"576486316948490001","order_status":"UNPAID","update_time":1644412885}}';

    tiktokPost($body)->assertOk();
    tiktokPost($body)->assertOk();

    expect(DB::table('inbox')->count())->toBe(1)
        ->and(DB::table('inbox')->first())->delivery_id->toBe('7327112393057371910')->topic->toBe('tiktok:1');
    Queue::assertPushed(ProcessInbox::class, 1);
});

it('refuses a TikTok webhook with a bad signature', function () {
    tiktokPost('{"type":1,"tts_notification_id":"1","data":{}}', 'deadbeef')->assertUnauthorized();
    expect(DB::table('inbox')->count())->toBe(0);
});

it('rejects a body that is not JSON after the signature check', function () {
    shopifyPost('not json')->assertStatus(400);
});
