<?php

namespace App\Domain\Channels;

use App\Domain\Sync\RateLimit\Throttled;
use App\Domain\Sync\RateLimit\TokenBucket;
use App\Models\ChannelListing;
use Illuminate\Support\Facades\Http;

/**
 * Shopify Admin GraphQL 2026-10. inventorySetQuantities with compare-and-swap (changeFromQuantity) and the
 *
 * @idempotent directive, both required since 2026-04. Cost points are taken before the call and the bucket is set
 * to what the server reports after it.
 */
final class ShopifyGateway implements ChannelGateway
{
    private const SET = <<<'GQL'
mutation inventorySetQuantities($input: InventorySetQuantitiesInput!, $idempotencyKey: String!) {
  inventorySetQuantities(input: $input) @idempotent(key: $idempotencyKey) {
    inventoryAdjustmentGroup { changes { name delta quantityAfterChange } }
    userErrors { code field message }
  }
}
GQL;

    private const GET = <<<'GQL'
query level($item: ID!, $location: ID!) {
  inventoryItem(id: $item) { inventoryLevel(locationId: $location) { quantities(names: ["available"]) { name quantity } } }
}
GQL;

    private readonly TokenBucket $bucket;

    public function __construct()
    {
        $this->bucket = new TokenBucket('shopify:points', config('channels.shopify.bucket_points'), config('channels.shopify.restore_per_second'));
    }

    public function setQuantity(ChannelListing $listing, int $quantity, string $idempotencyKey): PushResult
    {
        $body = $this->call(self::SET, (int) config('channels.shopify.mutation_cost'), [
            'idempotencyKey' => $idempotencyKey,
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'referenceDocumentUri' => "gid://channel-sync/StockPush/{$idempotencyKey}",
                'quantities' => [[
                    'inventoryItemId' => $listing->external_variant_id,
                    'locationId' => $listing->external_location_id,
                    'quantity' => $quantity,
                    'changeFromQuantity' => $listing->expectedChannelQty(),   // null opts out for the very first push
                ]],
            ],
        ]);

        /** @var list<array{code?: string, message?: string}> $errors */
        $errors = $body['data']['inventorySetQuantities']['userErrors'] ?? [];
        if ($errors === []) {
            return PushResult::applied($quantity);
        }
        if (collect($errors)->contains('code', 'CHANGE_FROM_QUANTITY_STALE')) {
            return PushResult::stale($this->currentQuantity($listing));
        }

        return PushResult::rejected(collect($errors)->map(fn ($e) => ($e['code'] ?? '').': '.($e['message'] ?? ''))->implode('; '));
    }

    public function currentQuantity(ChannelListing $listing): ?int
    {
        $body = $this->call(self::GET, 2, ['item' => $listing->external_variant_id, 'location' => $listing->external_location_id]);
        /** @var list<array{name: string, quantity: int}> $quantities */
        $quantities = $body['data']['inventoryItem']['inventoryLevel']['quantities'] ?? [];
        $q = collect($quantities)->firstWhere('name', 'available');

        return $q === null ? null : (int) $q['quantity'];
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function call(string $query, int $cost, array $variables): array
    {
        if (($wait = $this->bucket->take($cost)) > 0) {
            throw new Throttled('shopify', $wait, 'local cost bucket empty');
        }
        $url = rtrim(config('channels.shopify.base_url'), '/').'/admin/api/'.config('channels.shopify.api_version').'/graphql.json';
        $response = Http::withHeaders(['X-Shopify-Access-Token' => config('channels.shopify.access_token')])
            ->timeout(10)->acceptJson()->post($url, ['query' => $query, 'variables' => $variables]);

        if ($response->serverError()) {
            throw new ChannelError("Shopify {$response->status()}");
        }
        $body = $response->json() ?? [];
        $this->followServerCost($body);

        /** @var list<array<string, mixed>> $graphErrors */
        $graphErrors = $body['errors'] ?? [];
        if (collect($graphErrors)->contains(fn ($e) => ($e['extensions']['code'] ?? null) === 'THROTTLED') || $response->status() === 429) {
            throw new Throttled('shopify', $this->waitFor($body, $cost), 'THROTTLED');
        }
        if (! empty($body['errors'])) {
            throw new ChannelError('Shopify GraphQL error: '.json_encode($body['errors']));
        }

        return $body;
    }

    /** @param array<string, mixed> $body */
    private function followServerCost(array $body): void
    {
        $status = $body['extensions']['cost']['throttleStatus'] ?? null;
        if ($status !== null) {
            $this->bucket->setAvailable((float) $status['currentlyAvailable']);
        }
    }

    /**
     * Time until the bucket holds $cost points, from what the server said is left.
     *
     * @param  array<string, mixed>  $body
     */
    private function waitFor(array $body, int $cost): int
    {
        $status = $body['extensions']['cost']['throttleStatus'] ?? ['currentlyAvailable' => 0, 'restoreRate' => 100];

        return (int) ceil(max(0, $cost - $status['currentlyAvailable']) * 1000 / max(1, $status['restoreRate'])) + 100;
    }
}
