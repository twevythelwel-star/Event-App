<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring event series: a host defines a schedule once (frequency, first date, end) and EventBite
 * generates one draft event per occurrence, each linked back to its series so the whole run can be
 * managed, paused or cancelled together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_series', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            // The event the series repeats. Occurrence events are cloned from it.
            $table->uuid('template_event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->string('title');
            $table->string('frequency', 16); // weekly | biweekly | monthly
            $table->string('timezone', 64);
            $table->date('first_occurrence_date');
            $table->date('end_date')->nullable();
            $table->unsignedSmallInteger('occurrences_count')->default(8);
            $table->string('status', 16)->default('active'); // active | paused | cancelled
            $table->timestamps();

            $table->index(['organizer_id', 'status']);
            $table->index('template_event_id');
        });

        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'event_series_id')) {
                $table->foreignUuid('event_series_id')->nullable()->after('organizer_id')
                    ->constrained('event_series')->nullOnDelete();
                $table->index('event_series_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'event_series_id')) {
                // up() adds a standalone index alongside the foreign key; dropConstrainedForeignId
                // only removes the constraint, so the index must go first or SQLite refuses the
                // column drop ("error in index ... after drop column").
                $table->dropIndex(['event_series_id']);
                $table->dropConstrainedForeignId('event_series_id');
            }
        });

        Schema::dropIfExists('event_series');
    }
};
