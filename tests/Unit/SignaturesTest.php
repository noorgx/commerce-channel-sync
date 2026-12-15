<?php

use App\Domain\Channels\Signatures;

// Expected values were computed outside PHP (Python hmac) from the documented formulas, so these are fixed vectors.

it('accepts a Shopify webhook signed with the app secret over the raw body', function () {
    $body = '{"id":820982911946154508,"email":"jon@example.com"}';

    expect(Signatures::shopifyWebhookValid($body, 'LnwdZPLBbdjkBwPD/lDL1/rYEGby/GHPtL1aAH6Dxjc=', 'shpss_test_secret'))->toBeTrue()
        ->and(Signatures::shopifyWebhookValid($body.' ', 'LnwdZPLBbdjkBwPD/lDL1/rYEGby/GHPtL1aAH6Dxjc=', 'shpss_test_secret'))->toBeFalse()
        ->and(Signatures::shopifyWebhookValid($body, '', 'shpss_test_secret'))->toBeFalse();
});

it('accepts a TikTok Shop webhook: HMAC-SHA256 over app key + raw body, hex, in Authorization', function () {
    $body = '{"type":1,"tts_notification_id":"7327112393057371910","shop_id":"7494049642642441621","timestamp":1644412885,"data":{"order_id":"576486316948490001","order_status":"UNPAID","is_on_hold_order":false,"update_time":1644412885}}';
    $sig = '3031e87da60af578562fea2ddc798be14a102aa616fd2f92fdcb894bb9e687f8';

    expect(Signatures::tiktokWebhookValid($body, $sig, '38abcd', 'tts_test_secret'))->toBeTrue()
        ->and(Signatures::tiktokWebhookValid($body, $sig, 'other_app', 'tts_test_secret'))->toBeFalse()
        ->and(Signatures::tiktokWebhookValid($body, strtoupper($sig), '38abcd', 'tts_test_secret'))->toBeFalse();
});

it('signs a TikTok Shop API request over path, sorted params and body, wrapped in the secret', function () {
    $sign = Signatures::tiktokRequestSign(
        path: '/product/202309/products/1729382561353664372/inventory/update',
        query: ['timestamp' => '1623812664', 'shop_cipher' => 'GCP_XF90igAAAABh00qsWgtvOiGFNqyubMt3', 'app_key' => '38abcd',
            'sign' => 'ignored', 'access_token' => 'ignored'],
        body: '{"skus":[{"id":"1729592969712207013","inventory":[{"warehouse_id":"7068517275539719942","quantity":999}]}],"sku_warehouse_stock_update_mode":"INCREMENTAL"}',
        appSecret: 'tts_test_secret',
    );

    expect($sign)->toBe('d9c398aff0ff66d4beffa75de7168b883f345505eae28f48cf43c4ab18efc0f2');
});
