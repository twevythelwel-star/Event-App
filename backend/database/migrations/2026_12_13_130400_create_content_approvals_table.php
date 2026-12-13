<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content approval records: every approve / reject / request-changes decision on content that needs
 * review (social posts today; any future content type via the `approvable` morph). Append-style —
 * a decision is recorded once and never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->nullOnDelete();
            $table->morphs('approvable');                   // App\Models\SocialPost | …
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 20);                 // approved | rejected | changes_requested
            $table->text('notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_approvals');
    }
};
