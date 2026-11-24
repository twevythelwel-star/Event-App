<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Live Event Feed: host-published posts (schedule changes, offers, food
     * availability, performers, parking, emergencies) shown to attendees on
     * the event page, ticket page and staff terminal.
     */
    public function up(): void
    {
        Schema::create('event_feed_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('kind', 24)->default('general'); // schedule_change, offer, food, performer, parking, emergency, general
            $table->string('title');
            $table->text('body');
            $table->boolean('is_pinned')->default(false);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'created_at'], 'event_feed_event_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_feed_posts');
    }
};
