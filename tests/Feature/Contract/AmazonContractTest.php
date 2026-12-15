<?php

use App\Domain\Channels\AmazonGateway;
use App\Domain\Orders\Mappers\AmazonOrderMapper;
use App\Domain\Orders\OrderState;
use App\Models\Channel;
use App\Models\ChannelListing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

// Requests the Amazon gateway builds, checked against Amazon's official OpenAPI models (contracts/amazon/).

function spec(string $file): array
{
    return json_decode(file_get_contents(base_path("contracts/amazon/{$file}")), true, flags: JSON_THROW_ON_ERROR);
}

/** Every required property of a Swagger 2.0 definition is present, and enums hold allowed values. */
function conforms(array $spec, string $definition, array $value, string $at = ''): array
{
    $def = $spec['definitions'][$definition];
    $errors = [];
    foreach ($def['required'] ?? [] as $required) {
        if (! array_key_exists($required, $value)) {
            $errors[] = "{$at}{$definition}.{$required} is required";
        }
    }
    foreach ($value as $key => $v) {
        $prop = $def['properties'][$key] ?? null;
        if ($prop === null) {
            if (($def['additionalProperties'] ?? true) === false) {
                $errors[] = "{$at}{$definition}.{$key} is not in the model";
            }

            continue;
        }
        if (isset($prop['enum']) && ! in_array($v, $prop['enum'], true)) {
            $errors[] = "{$at}{$definition}.{$key}={$v} is not one of ".implode('|', $prop['enum']);
        }
        if (($prop['type'] ?? null) === 'array' && isset($prop['items']['$ref'])) {
            $ref = basename($prop['items']['$ref']);
            foreach ($v as $i => $item) {
                $errors = array_merge($errors, conforms($spec, $ref, $item, "{$at}{$key}[{$i}]."));
            }
        }
    }

    return $errors;
}

beforeEach(function () {
    Redis::flushdb();
    Http::fake([
        '*/auth/o2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
        '*/listings/*' => Http::response(['sku' => 'MUG-BLK', 'status' => 'ACCEPTED', 'submissionId' => 's', 'issues' => []]),
        '*/orders/2026-01-01/orders*' => Http::response(['orders' => [], 'pagination' => []]),
    ]);
});

it('builds patchListingsItem exactly as the Listings Items 2021-08-01 model defines it', function () {
    $spec = spec('listingsItems_2021-08-01.json');
    $op = $spec['paths']['/listings/2021-08-01/items/{sellerId}/{sku}']['patch'];
    $listing = ChannelListing::factory()->create(['channel_id' => Channel::factory()->create(['code' => 'amazon'])->id,
        'external_variant_id' => 'MUG-BLK', 'product_type' => 'PRODUCT']);

    app(AmazonGateway::class)->setQuantity($listing, 7, 'k');

    Http::assertSent(function (Request $r) use ($spec, $op) {
        if ($r->method() !== 'PATCH') {
            return false;
        }
        parse_str(parse_url($r->url(), PHP_URL_QUERY), $query);
        $requiredQuery = collect($op['parameters'])->where('in', 'query')->where('required', true)->pluck('name')->all();
        $errors = conforms($spec, 'ListingsItemPatchRequest', $r->data());
        expect($errors)->toBe([])
            ->and(array_diff($requiredQuery, array_keys($query)))->toBe([])
            ->and($op['operationId'])->toBe('patchListingsItem');

        return true;
    });
});

it('calls searchOrders with parameters that exist in the Orders 2026-01-01 model and allowed includedData', function () {
    $spec = spec('orders_2026-01-01.json');
    $params = collect($spec['paths']['/orders/2026-01-01/orders']['get']['parameters'])->keyBy('name');
    Channel::factory()->create(['code' => 'amazon']);

    app(AmazonGateway::class)->searchOrders(now()->subHour());

    Http::assertSent(function (Request $r) use ($params) {
        if (! str_contains($r->url(), '/orders/2026-01-01/orders')) {
            return false;
        }
        parse_str(parse_url($r->url(), PHP_URL_QUERY), $query);
        foreach ($query as $name => $value) {
            expect($params->has($name))->toBeTrue("{$name} is not a searchOrders parameter");
        }
        expect($params['includedData']['items']['enum'])->toContain($query['includedData'])
            ->and($params->filter(fn ($p) => $p['required'] ?? false)->keys()->diff(array_keys($query))->all())->toBe([]);

        return true;
    });
});

it('maps every fulfillment status the Orders model defines', function () {
    $statuses = spec('orders_2026-01-01.json')['definitions']['FulfillmentStatus']['enum'];

    foreach ($statuses as $status) {
        $data = AmazonOrderMapper::fromSearch(['orderId' => '1', 'lastUpdatedTime' => '2026-12-15T00:00:00Z',
            'fulfillment' => ['fulfillmentStatus' => $status], 'orderItems' => []]);
        expect($data->state)->toBeInstanceOf(OrderState::class);
    }
});

it('the checker itself rejects a request the model does not allow', function () {
    $errors = conforms(spec('listingsItems_2021-08-01.json'), 'ListingsItemPatchRequest',
        ['patches' => [['op' => 'remove', 'path' => '/attributes/fulfillment_availability']]]);   // JSON Patch "remove" is not in Amazon's enum

    expect($errors)->toContain('ListingsItemPatchRequest.productType is required')
        ->and(collect($errors)->contains(fn ($e) => str_contains($e, 'op=remove is not one of')))->toBeTrue();
});
