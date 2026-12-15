<?php

namespace App\Http\Controllers;

use App\Domain\Channels\Signatures;
use App\Jobs\ProcessInbox;
use App\Models\Channel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Verify, store once, answer fast. Shopify gives 5 seconds before it retries, so no work happens here:
 * the delivery goes to the inbox (unique per provider delivery id) and a job processes it.
 */
final class WebhookController
{
    public function shopify(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        if (! Signatures::shopifyWebhookValid($raw, (string) $request->header('X-Shopify-Hmac-Sha256'), config('channels.shopify.webhook_secret'))) {
            return response()->json(['error' => 'invalid signature'], 401);
        }

        return $this->store('shopify', (string) $request->header('X-Shopify-Webhook-Id'), (string) $request->header('X-Shopify-Topic'), $raw);
    }

    public function tiktok(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        if (! Signatures::tiktokWebhookValid($raw, (string) $request->header('Authorization'), config('channels.tiktok.app_key'), config('channels.tiktok.app_secret'))) {
            return response()->json(['error' => 'invalid signature'], 401);
        }
        $event = json_decode($raw, true);

        return $this->store('tiktok', (string) ($event['tts_notification_id'] ?? ''), 'tiktok:'.($event['type'] ?? 'unknown'), $raw);
    }

    private function store(string $channelCode, string $deliveryId, string $topic, string $raw): JsonResponse
    {
        if (! json_validate($raw) || $deliveryId === '') {
            return response()->json(['error' => 'malformed delivery'], 400);
        }
        $channelId = Channel::where('code', $channelCode)->value('id');
        $inserted = DB::table('inbox')->insertOrIgnore([
            'channel_id' => $channelId, 'delivery_id' => $deliveryId, 'topic' => $topic, 'payload' => $raw, 'received_at' => now(),
        ]);
        if ($inserted === 1) {
            ProcessInbox::dispatch((int) DB::table('inbox')->where('channel_id', $channelId)->where('delivery_id', $deliveryId)->value('id'));
        }

        return response()->json(['ok' => true, 'duplicate' => $inserted === 0]);
    }
}
