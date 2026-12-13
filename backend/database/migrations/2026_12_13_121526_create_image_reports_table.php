<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports filed by signed-in users against an event's images (flyer, gallery photo or menu photo).
 * Filing a report hides the image from the public until an admin or super admin restores or upholds
 * the report; the reviewed_* columns record that decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('kind', 16);                        // flyer | gallery | menu
            $table->string('target_id', 64)->nullable();       // event_media.id or menu_items.id; null for flyer
            $table->string('reason', 500);
            $table->string('status', 20)->default('pending_review')->index(); // pending_review | restored | upheld
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();
            $table->index(['event_id', 'kind', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_reports');
    }
};
