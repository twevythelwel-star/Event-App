<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social media posts: promotional content an organizer prepares for external channels. The lifecycle
 * is draft → pending_approval → approved → scheduled → published, with failed as the terminal state
 * for a publish attempt that could not complete. Approval and publish decisions live in
 * content_approvals and publishing_records; the images a post uses live in social_post_images.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignUuid('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->string('channel', 30);                  // instagram | facebook | x | tiktok | linkedin | other
            $table->text('caption');
            $table->string('status', 20)->default('draft')->index(); // draft | pending_approval | approved | scheduled | published | failed
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->string('provider', 60)->nullable();     // e.g. 'meta_graph', 'x_api' — set only by a real integration
            $table->string('provider_post_id', 120)->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamps();
            $table->index(['organizer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
    }
};
