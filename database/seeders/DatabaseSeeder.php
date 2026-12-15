<?php

namespace Database\Seeders;

use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Database\Seeder;

/**
 * Demo catalog: 24 SKUs, each listed on Shopify, TikTok Shop and Amazon with fixed external ids, so the simulator
 * can be seeded with the same ids (scripts/e2e.py). Test values only.
 */
class DatabaseSeeder extends Seeder
{
    public const SKUS = [
        ['Stoneware mug', ['MUG-BLK', 'MUG-WHT', 'MUG-SAGE']],
        ['Gooseneck kettle', ['KETTLE-1', 'KETTLE-2']],
        ['Coffee beans 1 kg', ['BEANS-ETH', 'BEANS-COL', 'BEANS-BRA', 'BEANS-DECAF']],
        ['Burr grinder', ['GRINDER-M', 'GRINDER-E']],
        ['Pour-over dripper', ['DRIP-CER', 'DRIP-GLS', 'DRIP-STL']],
        ['Paper filters', ['FILT-100', 'FILT-500']],
        ['Glass carafe', ['CARAFE-600', 'CARAFE-1000']],
        ['Digital scale', ['SCALE-1', 'SCALE-2']],
        ['Milk jug', ['JUG-350', 'JUG-600']],
        ['Travel cup', ['CUP-T1', 'CUP-T2']],
    ];

    public function run(): void
    {
        User::firstOrCreate(['email' => 'admin@sync.local.test'], ['name' => 'Ops admin', 'password' => bcrypt(config('app.demo_admin_password')), 'is_admin' => true]);

        $channels = collect([
            ['code' => 'shopify', 'name' => 'Shopify', 'buffer' => 0, 'allocation_pct' => 100, 'conflict_rule' => 'ledger_wins'],
            ['code' => 'tiktok', 'name' => 'TikTok Shop', 'buffer' => 1, 'allocation_pct' => 100, 'conflict_rule' => 'channel_adjusts_ledger'],
            ['code' => 'amazon', 'name' => 'Amazon', 'buffer' => 2, 'allocation_pct' => 100, 'conflict_rule' => 'ledger_wins'],
        ])->map(fn ($c) => Channel::updateOrCreate(['code' => $c['code']], $c));

        $i = 0;
        foreach (self::SKUS as [$title, $skus]) {
            $product = Product::firstOrCreate(['title' => $title]);
            foreach ($skus as $sku) {
                $i++;
                $variant = Variant::firstOrCreate(['sku' => $sku], ['product_id' => $product->id, 'title' => "{$title} {$sku}"]);
                StockLevel::firstOrCreate(['variant_id' => $variant->id], ['on_hand' => 40 + ($i % 5) * 10]);
                foreach ($channels as $channel) {
                    ChannelListing::firstOrCreate(['channel_id' => $channel->id, 'variant_id' => $variant->id], self::external($channel->code, $i, $sku));
                }
            }
        }
    }

    /** @return array<string, string|null> */
    public static function external(string $channel, int $i, string $sku): array
    {
        return match ($channel) {
            'shopify' => ['external_variant_id' => 'gid://shopify/InventoryItem/'.(40000 + $i), 'external_location_id' => 'gid://shopify/Location/1'],
            'tiktok' => ['external_product_id' => (string) (1729382561353660000 + $i), 'external_variant_id' => (string) (2729382476852920000 + $i),
                'external_location_id' => '7068517275539719942'],
            'amazon' => ['external_variant_id' => $sku, 'product_type' => 'PRODUCT'],
            default => throw new \InvalidArgumentException("unknown channel {$channel}"),
        };
    }
}
