<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $t) {
            $t->id();
            $t->string('code', 16)->unique();                 // shopify | tiktok | amazon
            $t->string('name');
            $t->boolean('enabled')->default(true);
            // What to do when someone edits stock directly on the channel: put the ledger value back, or move the ledger.
            $t->string('conflict_rule', 32)->default('ledger_wins');
            $t->unsignedInteger('buffer')->default(0);       // units held back from this channel
            $t->unsignedTinyInteger('allocation_pct')->default(100);
            $t->timestamps();
        });
        DB::statement("alter table channels add constraint channels_conflict_rule check (conflict_rule in ('ledger_wins', 'channel_adjusts_ledger'))");
        DB::statement('alter table channels add constraint channels_allocation_pct check (allocation_pct between 0 and 100)');

        // Where one SKU lives on one channel, and what we last told it.
        Schema::create('channel_listings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variant_id')->constrained()->cascadeOnDelete();
            $t->string('external_product_id', 64)->nullable();    // TikTok product_id
            $t->string('external_variant_id', 128);               // Shopify inventoryItem GID, TikTok sku_id, Amazon seller SKU
            $t->string('external_location_id', 128)->nullable();  // Shopify location GID, TikTok warehouse_id
            $t->string('product_type', 64)->nullable();           // Amazon productType for patchListingsItem
            $t->integer('last_pushed_qty')->nullable();
            $t->unsignedBigInteger('pushed_version')->default(0);
            $t->unsignedBigInteger('dirty_version')->default(0);  // > pushed_version means a push is owed
            $t->integer('last_known_channel_qty')->nullable();    // Shopify compare-and-swap value
            $t->timestamp('last_pushed_at')->nullable();
            $t->timestamps();
            $t->unique(['channel_id', 'variant_id']);
            $t->unique(['channel_id', 'external_variant_id']);    // inbound events resolve a listing by channel id
            $t->index(['channel_id', 'dirty_version', 'pushed_version']);   // reconciler: listings that still owe a push
        });

        Schema::create('channel_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->string('external_id', 64);
            $t->string('state', 16);                  // reserved | shipped | cancelled
            $t->string('channel_status', 32);
            $t->boolean('oversold')->default(false);
            $t->timestamp('placed_at')->nullable();
            $t->timestamp('channel_updated_at')->nullable();   // ignore older status updates that arrive late
            $t->timestamps();
            $t->unique(['channel_id', 'external_id']);
            $t->index(['oversold', 'created_at']);
        });
        DB::statement("alter table channel_orders add constraint channel_orders_state check (state in ('reserved', 'shipped', 'cancelled'))");

        Schema::create('channel_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variant_id')->nullable()->constrained()->nullOnDelete();
            $t->string('sku', 64);
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('reserved_quantity')->default(0);   // less than quantity when stock ran out
        });

        // Every webhook delivery exactly once: the provider's delivery id is unique per channel.
        Schema::create('inbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->string('delivery_id', 128);
            $t->string('topic', 64);
            $t->json('payload');
            $t->timestamp('received_at')->useCurrent();
            $t->timestamp('processed_at')->nullable();
            $t->string('error')->nullable();
            $t->unique(['channel_id', 'delivery_id']);
            $t->index('processed_at');
        });

        // What the admin needs to see: drift found, channel edits, oversells, throttling, dead pushes.
        Schema::create('sync_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('variant_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 32);
            $t->string('message');
            $t->json('context')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['kind', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['sync_events', 'inbox', 'channel_order_lines', 'channel_orders', 'channel_listings', 'channels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
