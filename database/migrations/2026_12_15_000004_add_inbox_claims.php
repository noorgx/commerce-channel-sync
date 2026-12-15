<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Batch workers claim rows briefly instead of holding row locks while they apply orders.
        Schema::table('inbox', fn (Blueprint $t) => $t->timestamp('claimed_until')->nullable()->after('processed_at'));
    }

    public function down(): void
    {
        Schema::table('inbox', fn (Blueprint $t) => $t->dropColumn('claimed_until'));
    }
};
