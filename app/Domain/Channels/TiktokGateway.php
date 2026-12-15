<?php

namespace App\Domain\Channels;

use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\RateLimit\TokenBucket;
use App\Models\ChannelListing;
use Illuminate\Support\Facades\Http;

/**
 * TikTok Shop Open API 202309. Signed requests (app_key, timestamp, shop_cipher, sign; token in x-tts-access-token).
 * Inventory uses INCREMENTAL mode: only this SKU's warehouse changes, nothing is unlinked (TikTok's own advice for
 * inventory sync). A response with code 0 can still carry per-SKU errors, so both levels are checked.
 */
final class TiktokGateway implements ChannelGateway
{
    private readonly TokenBucket $bucket;

    public function __construct()
    {
        $qps = (int) config('channels.tiktok.qps');
        $this->bucket = new TokenBucket('tiktok:api', $qps, $qps);
    }

    public function setQuantity(ChannelListing $listing, int $quantity, string $idempotencyKey): PushResult
    {
        $body = $this->request('POST', "/product/202309/products/{$listing->external_product_id}/inventory/update", [], [
            'skus' => [['id' => $listing->external_variant_id, 'inventory' => [['warehouse_id' => $listing->external_location_id, 'quantity' => $quantity]]]],
            'sku_warehouse_stock_update_mode' => 'INCREMENTAL',
        ]);

        /** @var list<array<string, mixed>> $errors */
        $errors = $body['data']['errors'] ?? [];
        if ($errors !== []) {
            $why = collect($errors)->flatMap(fn ($e) => array_merge([$e['message'] ?? ''], array_column($e['detail']['extra_errors'] ?? [], 'message')))
                ->filter()->implode('; ');

            return PushResult::rejected($why);
        }

        return PushResult::applied($quantity);
    }

    public function currentQuantity(ChannelListing $listing): ?int
    {
        return null;   // no compare-and-swap on TikTok; drift arrives as webhook type 71 (Inventory Changed By Shop)
    }

    /**
     * Get Order Detail (202507), up to 50 ids per call.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function orderDetails(array $ids): array
    {
        return $this->request('GET', '/order/202507/orders', ['ids' => implode(',', $ids)])['data']['orders'] ?? [];
    }

    /**
     * @param  array<string, string>  $params  extra query parameters (signed too)
     * @param  array<string, mixed>|null  $payload  JSON body for POST; GET has none, so the signature has no body part
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $params, ?array $payload = null): array
    {
        if (($wait = $this->bucket->take()) > 0) {
            throw new Throttled('tiktok', $wait, 'local QPS cap');
        }
        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $query = $params + ['app_key' => config('channels.tiktok.app_key'), 'timestamp' => (string) time(), 'shop_cipher' => config('channels.tiktok.shop_cipher')];
        $query['sign'] = Signatures::tiktokRequestSign($path, $query, $body, config('channels.tiktok.app_secret'));
        $url = rtrim(config('channels.tiktok.base_url'), '/').$path.'?'.http_build_query($query);

        $http = Http::withHeaders(['x-tts-access-token' => config('channels.tiktok.access_token')])->timeout(10);
        $response = $method === 'GET' ? $http->get($url) : $http->withBody($body, 'application/json')->post($url);

        if ($response->status() === 429) {
            throw new Throttled('tiktok', 1000, 'HTTP 429');
        }
        if ($response->serverError()) {
            throw new ChannelError("TikTok {$response->status()}");
        }
        $json = $response->json() ?? [];
        $code = (int) ($json['code'] ?? -1);
        if (in_array($code, config('channels.tiktok.throttle_codes'), true)) {
            throw new Throttled('tiktok', 1000, "code {$code}");
        }
        if ($code !== 0) {
            throw new ChannelError("TikTok code {$code}: ".($json['message'] ?? ''));
        }

        return $json;
    }
}
