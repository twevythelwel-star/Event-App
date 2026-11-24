<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Post-purchase event reviews. One review per user per event; only customers
     * with a settled order for that event may write one. Moderation is a simple
     * visibility flag the host controls.
     */
    public function up(): void
    {
        Schema::create('event_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('order_id')->nullable();
            $table->unsignedTinyInteger('rating'); // 1–5
            $table->string('title', 120)->nullable();
            $table->text('body')->nullable();
            $table->boolean('is_visible')->default(true)->index();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_reviews');
    }
};
