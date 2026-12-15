<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The warehouse ledger is the source of truth: channels only ever receive absolute quantities computed from it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->timestamps();
        });

        Schema::create('variants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('sku', 64)->unique();
            $t->string('title');
            $t->timestamps();
        });

        Schema::create('stock_levels', function (Blueprint $t) {
            $t->foreignId('variant_id')->primary()->constrained()->cascadeOnDelete();
            $t->unsignedInteger('on_hand')->default(0);
            $t->unsignedInteger('reserved')->default(0);
            // Bumped on every change. Channel pushes record the version they sent, so an older push never overwrites a newer one.
            $t->unsignedBigInteger('version')->default(0);
            $t->timestamp('updated_at')->nullable();
        });
        DB::statement('alter table stock_levels add constraint stock_reserved_within_on_hand check (reserved <= on_hand)');

        Schema::create('stock_moves', function (Blueprint $t) {
            $t->id();
            $t->foreignId('variant_id')->constrained()->cascadeOnDelete();
            $t->integer('delta_on_hand');
            $t->integer('delta_reserved');
            $t->string('reason', 32);            // reserve | release | ship | receive | adjust | channel_adjust
            $t->string('reference', 128)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['variant_id', 'created_at']);    // stock history per SKU in the admin
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_moves');
        Schema::dropIfExists('stock_levels');
        Schema::dropIfExists('variants');
        Schema::dropIfExists('products');
    }
};
