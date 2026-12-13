<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Image generation jobs: one row per requested promotional image, tracking its status
 * (queued → processing → completed | failed), attempts, prompt/model metadata, the attached
 * result and the last error. `active_key` is unique while a job is queued or processing, which
 * makes duplicate requests for the same event + image kind impossible; it is cleared on
 * completion or failure so a deliberate regeneration can be queued again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_generation_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->nullOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('kind', 20);                    // flyer | gallery | cover
            $table->string('status', 20)->default('queued')->index(); // queued | processing | completed | failed
            $table->string('active_key', 64)->nullable()->unique();   // "{event_id}:{kind}" while queued/processing
            $table->uuid('batch_id')->nullable()->index();
            $table->text('prompt');
            $table->text('negative_prompt')->nullable();
            $table->string('model', 160)->nullable();
            $table->json('params')->nullable();            // width/height/steps/cfg used for this job
            $table->string('result_type', 30)->nullable(); // flyer | event_media
            $table->string('result_id', 64)->nullable();   // event_media id, or the event id for a flyer
            $table->string('output_path', 500)->nullable(); // raw generated file before attach (for audit/retry)
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['event_id', 'kind']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_generation_jobs');
    }
};
