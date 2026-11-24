<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public discovery queries (HomeSections::upcoming, EventController::index,
 * sitemap) all filter events by status + visibility + event_date_iso and order
 * by date. A composite index lets the database satisfy the filter and the
 * ordering from one index scan instead of a filesort over published rows.
 */
return new class extends Migration
{
    private const INDEX = 'events_public_listing_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('events', self::INDEX)) {
            Schema::table('events', fn (Blueprint $t) => $t->index(['status', 'visibility', 'event_date_iso'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('events', self::INDEX)) {
            Schema::table('events', fn (Blueprint $t) => $t->dropIndex(self::INDEX));
        }
    }
};
