<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_pass_products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organizer_id');
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('price_minor')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->date('valid_from');
            $table->date('valid_until');
            $table->unsignedInteger('max_redemptions')->nullable(); // null = one admission per covered event
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('organizer_id')->references('id')->on('organizers')->cascadeOnDelete();
            $table->index(['organizer_id', 'is_active']);
        });

        Schema::create('pass_purchases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('product_id');
            $table->uuid('organizer_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('order_id')->nullable(); // reserved for the paid-checkout path
            $table->string('token', 80);
            $table->string('token_hash', 64)->unique();
            $table->string('status', 16)->default('active'); // active | revoked
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('event_pass_products')->cascadeOnDelete();
            $table->foreign('organizer_id')->references('id')->on('organizers')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->index(['user_id', 'status']);
        });

        Schema::create('pass_redemptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('pass_purchase_id');
            $table->uuid('event_id');
            $table->foreignId('verified_by')->constrained('users');
            $table->timestamp('checked_in_at');
            $table->timestamps();

            $table->foreign('pass_purchase_id')->references('id')->on('pass_purchases')->cascadeOnDelete();
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
            $table->unique(['pass_purchase_id', 'event_id']); // one admission per pass per event
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pass_redemptions');
        Schema::dropIfExists('pass_purchases');
        Schema::dropIfExists('event_pass_products');
    }
};
