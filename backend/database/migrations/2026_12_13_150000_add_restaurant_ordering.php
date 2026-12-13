<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant ordering: orders placed against a restaurant profile instead of an event
 * (orders.event_id stays null), menu lines pointing at the standing restaurant menu, and
 * per-dish extras (options) customers can add at order time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUuid('restaurant_profile_id')->nullable()->after('event_id')
                ->constrained('restaurant_profiles')->nullOnDelete();
            $table->index('restaurant_profile_id');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignUuid('restaurant_menu_item_id')->nullable()->after('menu_item_id')
                ->constrained('restaurant_menu_items')->nullOnDelete();
        });
        Schema::table('restaurant_menu_items', function (Blueprint $table) {
            // Extras a customer can add: [{"name": "Extra jerk sauce", "price_minor": 150}]
            $table->json('options')->nullable()->after('dietary_tags');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_menu_items', function (Blueprint $table) {
            $table->dropColumn('options');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('restaurant_menu_item_id');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('restaurant_profile_id');
        });
    }
};
