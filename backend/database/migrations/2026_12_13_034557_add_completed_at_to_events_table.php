<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an event was marked completed: by the scheduler once its end passed, or by its host or an administrator
 * (EventCompletion, decision 0012). The status stays "published" so past-event pages, reviews and surveys keep
 * working. The index serves the scheduler's search for published events that ended but are not yet completed.
 */
return new class extends Migration
{
    private const INDEX = 'events_status_completed_ends_idx';

    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->timestamp('completed_at')->nullable()->after('ends_at');
            $table->index(['status', 'completed_at', 'ends_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('completed_at');
        });
    }
};
