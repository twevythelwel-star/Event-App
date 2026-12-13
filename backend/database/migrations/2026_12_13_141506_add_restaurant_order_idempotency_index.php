<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant orders keep idempotency per restaurant: the existing unique index is
 * (event_id, idempotency_key) and event_id is NULL for restaurant orders, and MySQL
 * treats NULLs as distinct — so restaurant orders need their own unique pair.
 * preorder_for stores the requested ready time for preorder orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('preorder_for')->nullable()->after('delivery_location');
            $table->unique(['restaurant_profile_id', 'idempotency_key'], 'orders_restaurant_idem_unique');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_restaurant_idem_unique');
            $table->dropColumn('preorder_for');
        });
    }
};
