<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 2 — Live Event Command Center.
     * staff_activity_logs records event-day staff actions (scans, handovers, station work) for
     * performance metrics; live_alerts persists operational alerts (capacity, inventory,
     * payments, coverage) so hosts see them until resolved.
     */
    public function up(): void
    {
        Schema::create('staff_activity_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organizer_id')->nullable()->index();
            $table->uuid('event_id')->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 64)->index();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'user_id', 'created_at']);
        });

        Schema::create('live_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organizer_id')->nullable()->index();
            $table->uuid('event_id')->nullable()->index();
            $table->string('type', 64)->index();
            $table->string('severity', 16)->default('warning'); // info | warning | critical
            $table->string('message');
            $table->json('context')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'type', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_alerts');
        Schema::dropIfExists('staff_activity_logs');
    }
};
