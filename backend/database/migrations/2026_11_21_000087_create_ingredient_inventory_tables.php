<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ingredient-level inventory: recipes linking menu items to ingredients,
     * a signed stock-movement ledger (purchases, sales, waste, adjustments)
     * and low-stock thresholds. Item-level available_stock remains the hard
     * sales gate; ingredients are the planning/cost layer beneath it.
     */
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name');
            $table->string('unit', 16)->default('g'); // g, kg, ml, l, pcs
            $table->unsignedBigInteger('unit_cost_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->decimal('stock_quantity', 12, 3)->default(0);
            $table->decimal('low_stock_threshold', 12, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['event_id', 'is_active'], 'ingredients_event_active_idx');
        });

        Schema::create('menu_item_ingredients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->foreignUuid('ingredient_id')->constrained('ingredients')->cascadeOnDelete();
            $table->decimal('quantity_per_unit', 12, 3); // amount of ingredient per one menu item sold
            $table->foreignUuid('substitute_ingredient_id')->nullable()->constrained('ingredients')->nullOnDelete();
            $table->timestamps();

            $table->unique(['menu_item_id', 'ingredient_id'], 'menu_item_ingredients_unique');
        });

        Schema::create('ingredient_stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ingredient_id')->constrained('ingredients')->cascadeOnDelete();
            $table->decimal('delta', 12, 3); // signed: positive in, negative out
            $table->string('reason', 24);    // purchase, order_sale, refund_return, waste, adjustment
            $table->foreignUuid('order_id')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['ingredient_id', 'created_at'], 'ingredient_movements_ing_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stock_movements');
        Schema::dropIfExists('menu_item_ingredients');
        Schema::dropIfExists('ingredients');
    }
};
