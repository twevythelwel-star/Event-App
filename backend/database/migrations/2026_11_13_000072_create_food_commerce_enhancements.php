<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 food commerce enhancements:
 *
 * - pickup_windows: the event's configured pickup slots materialized as rows so orders can reference
 *   them by id (the "HH:MM-HH:MM" key on orders.pickup_window stays the human key and is kept in sync).
 *   The host still edits slots through events.food_pickup_windows; PickupWindowService mirrors them here.
 * - order_status_histories: an append-only trail of every order/payment/fulfillment status change, so
 *   customers and hosts can see placed → confirmed → preparing → ready → picked up.
 * - order_modifications: one row per customer order modification, with the before/after totals and the
 *   field-level changes, so price recalculations stay auditable.
 * - orders: pickup_window_id link, dietary_requirements chosen at checkout.
 * - order_items: customizations JSON (e.g. removed ingredients) frozen with the line.
 *
 * Additive only: every column is nullable or has a default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_windows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('key', 11);
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->unsignedInteger('max_orders')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['event_id', 'key'], 'pickup_windows_event_key_unique');
            $table->index(['event_id', 'is_active'], 'pickup_windows_event_active_idx');
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('status', 30);
            $table->string('fulfillment_status', 30)->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'created_at'], 'order_status_histories_order_idx');
        });

        Schema::create('order_modifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 30)->default('customer');
            $table->text('reason')->nullable();
            $table->json('changes')->nullable();
            $table->unsignedBigInteger('subtotal_before_minor');
            $table->unsignedBigInteger('total_before_minor');
            $table->unsignedBigInteger('subtotal_after_minor');
            $table->unsignedBigInteger('total_after_minor');
            $table->string('currency', 3)->default('USD');
            $table->timestamps();

            $table->index(['order_id', 'created_at'], 'order_modifications_order_idx');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUuid('pickup_window_id')->nullable()->after('pickup_window')
                ->constrained('pickup_windows')->nullOnDelete();
            $table->json('dietary_requirements')->nullable()->after('delivery_location');

            $table->index('pickup_window_id', 'orders_pickup_window_id_idx');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->json('customizations')->nullable()->after('special_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('customizations');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_pickup_window_id_idx');
            $table->dropConstrainedForeignId('pickup_window_id');
            $table->dropColumn('dietary_requirements');
        });
        Schema::dropIfExists('order_modifications');
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('pickup_windows');
    }
};
