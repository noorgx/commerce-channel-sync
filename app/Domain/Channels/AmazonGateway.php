<?php

namespace App\Domain\Channels;

use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\RateLimit\TokenBucket;
use App\Models\ChannelListing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Amazon SP-API. Login with Amazon access token (refresh_token grant, cached for its hour), then
 * Listings Items 2021-08-01 patchListingsItem replacing fulfillment_availability for the DEFAULT (merchant)
 * channel, as Amazon's Multi-Location Inventory guide shows. Usage plan: 5 requests/s, burst 5.
 */
final class AmazonGateway implements ChannelGateway
{
    private readonly TokenBucket $patchBucket;

    private readonly TokenBucket $searchBucket;

    public function __construct()
    {
        $this->patchBucket = new TokenBucket('amazon:patchListingsItem', config('channels.amazon.patch_burst'), config('channels.amazon.patch_rps'));
        $this->searchBucket = new TokenBucket('amazon:searchOrders', config('channels.amazon.search_burst'), config('channels.amazon.search_rps'));
    }

    /**
     * Orders API 2026-01-01 searchOrders, one page. Usage plan 0.0056 requests/s (one every ~3 min), burst 20.
     *
     * @return array{orders: list<array<string, mixed>>, next: ?string}
     */
    public function searchOrders(\DateTimeInterface $updatedAfter, ?string $paginationToken = null): array
    {
        if (($wait = $this->searchBucket->take()) > 0) {
            throw new Throttled('amazon', $wait, 'searchOrders usage plan');
        }
        $query = ['marketplaceIds' => config('channels.amazon.marketplace_id'), 'includedData' => 'FULFILLMENT', 'maxResultsPerPage' => 100]
            + ($paginationToken === null ? ['lastUpdatedAfter' => Carbon::instance($updatedAfter)->utc()->format('Y-m-d\\TH:i:s\\Z')]
                : ['paginationToken' => $paginationToken]);
        $response = Http::withHeaders(['x-amz-access-token' => $this->accessToken()])->timeout(15)->acceptJson()
            ->get(rtrim(config('channels.amazon.base_url'), '/').'/orders/2026-01-01/orders?'.http_build_query($query));

        if ($response->status() === 429) {
            throw new Throttled('amazon', 180_000, 'searchOrders 429');
        }
        if (! $response->ok()) {
            throw new ChannelError("Amazon searchOrders {$response->status()}");
        }

        return ['orders' => $response->json('orders') ?? [], 'next' => $response->json('pagination.nextToken')];
    }

    public function setQuantity(ChannelListing $listing, int $quantity, string $idempotencyKey): PushResult
    {
        if (($wait = $this->patchBucket->take()) > 0) {
            throw new Throttled('amazon', $wait, 'patchListingsItem usage plan');
        }
        $seller = config('channels.amazon.seller_id');
        $url = rtrim(config('channels.amazon.base_url'), '/')."/listings/2021-08-01/items/{$seller}/".rawurlencode($listing->external_variant_id)
            .'?marketplaceIds='.config('channels.amazon.marketplace_id');

        $response = Http::withHeaders(['x-amz-access-token' => $this->accessToken()])->timeout(10)->acceptJson()
            ->patch($url, [
                'productType' => $listing->product_type ?? 'PRODUCT',
                'patches' => [[
                    'op' => 'replace',
                    'path' => '/attributes/fulfillment_availability',
                    'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $quantity]],
                ]],
            ]);

        if ($response->status() === 429) {
            throw new Throttled('amazon', 1000, 'HTTP 429 '.$response->header('x-amzn-RateLimit-Limit'));
        }
        if ($response->status() === 401 || $response->status() === 403) {
            Cache::forget('amazon:lwa');
            throw new ChannelError("Amazon {$response->status()}: token refused");
        }
        if ($response->serverError()) {
            throw new ChannelError("Amazon {$response->status()}");
        }
        $body = $response->json() ?? [];
        if (($body['status'] ?? null) === 'ACCEPTED') {
            return PushResult::applied($quantity);
        }

        /** @var list<array{message?: string}> $issues */
        $issues = $body['issues'] ?? $body['errors'] ?? [];

        return PushResult::rejected(collect($issues)->pluck('message')->implode('; ') ?: 'not accepted');
    }

    public function currentQuantity(ChannelListing $listing): ?int
    {
        return null;   // the next push sets the absolute value; Amazon has no compare-and-swap for quantity
    }

    private function accessToken(): string
    {
        return Cache::remember('amazon:lwa', now()->addMinutes(55), function () {
            $r = Http::asForm()->timeout(10)->post(config('channels.amazon.lwa_url'), [
                'grant_type' => 'refresh_token',
                'refresh_token' => config('channels.amazon.refresh_token'),
                'client_id' => config('channels.amazon.client_id'),
                'client_secret' => config('channels.amazon.client_secret'),
            ]);
            if (! $r->ok()) {
                throw new ChannelError("LWA token exchange failed: {$r->status()}");
            }

            return (string) $r->json('access_token');
        });
    }
}
