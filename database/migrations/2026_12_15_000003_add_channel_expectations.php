<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_listings', function (Blueprint $t) {
            // Channels lower their own stock when they take an order (and raise it on cancel) before we push.
            // Expected channel value = last_known_channel_qty + pending_channel_delta, so those changes are not drift.
            $t->integer('pending_channel_delta')->default(0)->after('last_known_channel_qty');
        });
        Schema::table('channels', function (Blueprint $t) {
            $t->timestamp('poll_cursor')->nullable()->after('allocation_pct');   // Amazon: lastUpdatedAfter for the next search
        });
    }

    public function down(): void
    {
        Schema::table('channel_listings', fn (Blueprint $t) => $t->dropColumn('pending_channel_delta'));
        Schema::table('channels', fn (Blueprint $t) => $t->dropColumn('poll_cursor'));
    }
};
