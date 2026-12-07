<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An organizer's check-ins, newest first, for the host dashboard's activity timeline and checked-in count. Without
 * it the latest check-ins are found by reading and sorting all of the organizer's orders (the existing check-in
 * index is per event). Forward-only and data-free.
 */
return new class extends Migration
{
    private const INDEX = 'orders_org_checked_in_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', fn (Blueprint $table) => $table->index(['organizer_id', 'checked_in_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
