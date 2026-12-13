<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The images attached to a social post. `imageable` points at the stored image record — an event
 * media row, a library photo, or an event itself (meaning its flyer) — so posts always reference
 * real, moderated media rather than copied files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_post_images', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('social_post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->morphs('imageable');                    // App\Models\EventMedia | LibraryPhoto | Event (flyer)
            $table->string('role', 10)->default('supporting'); // primary | supporting
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['social_post_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_images');
    }
};
