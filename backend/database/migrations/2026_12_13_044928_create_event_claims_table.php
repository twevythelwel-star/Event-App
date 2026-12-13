<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requests from a host to take over a directory listing (decision 0015). A platform administrator approves or
 * rejects each one; the row stays as the record of who asked, with what evidence, and who decided. Deleting the
 * event, the claimant or their organizer is refused while a claim points at it, so the history cannot vanish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_claims', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            $table->string('evidence_type', 16);
            $table->string('evidence', 2048);
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_claims');
    }
};
