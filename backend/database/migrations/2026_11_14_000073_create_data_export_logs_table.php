<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * GDPR audit trail for personal-data exports: who exported which attendees'
     * data, for which event, in which format, with which filters, and whether
     * the output was anonymized. Records are append-only (see DataExportLog).
     */
    public function up(): void
    {
        Schema::create('data_export_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('organizer_id')->index();
            $table->string('event_id')->index();
            $table->string('user_id')->nullable()->index(); // the host who ran the export
            $table->string('format', 10)->default('csv');    // csv | json | pdf
            $table->json('filters')->nullable();             // ticket_type, status, attendance, date range, anonymize
            $table->unsignedInteger('row_count')->default(0);
            $table->boolean('anonymized')->default(false);
            $table->string('status', 20)->default('completed'); // completed | failed
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_export_logs');
    }
};
