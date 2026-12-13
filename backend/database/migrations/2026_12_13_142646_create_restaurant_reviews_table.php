<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer reviews of a restaurant, separate from event reviews. A review can link to the
 * paid restaurant order that earned it (verified purchase) and is moderated by the host.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('restaurant_profile_id')->constrained('restaurant_profiles')->cascadeOnDelete();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->unsignedTinyInteger('rating');               // 1–5
            $table->string('title', 160)->nullable();
            $table->text('body')->nullable();
            $table->string('customer_name', 120)->nullable();   // shown for guest reviewers
            $table->boolean('is_verified_purchase')->default(false);
            $table->boolean('is_visible')->default(true)->index();
            $table->text('host_response')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['restaurant_profile_id', 'is_visible']);
            // One review per customer per restaurant.
            $table->unique(['restaurant_profile_id', 'user_id'], 'restaurant_reviews_profile_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_reviews');
    }
};
