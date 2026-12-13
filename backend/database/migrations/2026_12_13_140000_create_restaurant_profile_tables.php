<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The dedicated restaurant identity for food-business organizers: business profile (story, cuisine,
 * hours, location with home-based privacy, ordering modes), a standing menu, promotions and a food
 * photo gallery. Events stay event-scoped; this is the restaurant's own storefront data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->unique()->constrained('organizers')->cascadeOnDelete();
            $table->string('tagline', 160)->nullable();
            $table->text('story')->nullable();
            $table->string('cuisine_focus', 120)->nullable();
            $table->unsignedSmallInteger('year_established')->nullable();
            // {"mon":{"open":"09:00","close":"17:00"}, ..., "sun":{"closed":true}}
            $table->json('hours')->nullable();
            $table->string('street_address', 190)->nullable();
            $table->string('address_line2', 190)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('region', 80)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country_code', 2)->default('US');
            // Home-based and other privacy-conscious businesses keep their street address private.
            $table->boolean('show_address')->default(false);
            // Subset of ['pickup', 'delivery', 'preorder']
            $table->json('ordering_modes')->nullable();
            $table->text('pickup_instructions')->nullable();
            $table->text('delivery_notes')->nullable();
            $table->text('preorder_note')->nullable();
            $table->string('food_permit_reference', 120)->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestamps();
        });

        Schema::create('restaurant_menu_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_minor');
            $table->char('currency', 3);
            $table->string('category', 60)->default('Mains');
            $table->string('portion_size', 80)->nullable();
            $table->json('dietary_tags')->nullable();
            $table->string('photo_path')->nullable();
            $table->json('photo_variants')->nullable();
            $table->unsignedInteger('photo_width')->nullable();
            $table->unsignedInteger('photo_height')->nullable();
            $table->string('photo_alt_text', 190)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['organizer_id', 'is_active', 'category']);
        });

        Schema::create('restaurant_promotions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('promo_label', 80)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organizer_id', 'is_active']);
        });

        Schema::create('restaurant_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->string('path');
            $table->json('variants')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('mime_type', 60)->nullable();
            $table->string('caption', 190)->nullable();
            $table->string('kind', 30)->default('gallery');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['organizer_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_photos');
        Schema::dropIfExists('restaurant_promotions');
        Schema::dropIfExists('restaurant_menu_items');
        Schema::dropIfExists('restaurant_profiles');
    }
};
