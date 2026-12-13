<?php

declare(strict_types=1);

use App\Models\Event;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        Schema::table('events', function (Blueprint $table) use ($driver): void {
            if (! Schema::hasColumn('events', 'max_ticket_price_minor')) {
                $table->unsignedInteger('max_ticket_price_minor')->nullable()->index()->after('min_ticket_price_minor');
            }
            if (in_array($driver, ['mysql', 'pgsql'], true) && ! Schema::hasIndex('events', 'events_search_fulltext')) {
                $table->fullText(['title', 'tagline', 'description'], 'events_search_fulltext');
            }
        });

        DB::table('events')->select(['id', 'currency', 'ticket_tiers'])->orderBy('id')->chunk(100, function ($rows): void {
            foreach ($rows as $row) {
                $tiers = is_string($row->ticket_tiers) ? json_decode($row->ticket_tiers, true) : (array) ($row->ticket_tiers ?? []);
                $summary = Event::summarizeTicketPrices($tiers, (string) ($row->currency ?: 'USD'));
                DB::table('events')->where('id', $row->id)->update([
                    'min_ticket_price_minor' => $summary['min_minor'],
                    'max_ticket_price_minor' => $summary['max_minor'],
                    'has_free_tier' => $summary['has_free_tier'],
                ]);
            }
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'pgsql'], true) && Schema::hasIndex('events', 'events_search_fulltext')) {
            Schema::table('events', fn (Blueprint $table) => $table->dropFullText('events_search_fulltext'));
        }

        if (Schema::hasIndex('events', 'events_max_ticket_price_minor_index')) {
            Schema::table('events', fn (Blueprint $table) => $table->dropIndex('events_max_ticket_price_minor_index'));
        }

        if (Schema::hasColumn('events', 'max_ticket_price_minor')) {
            Schema::table('events', fn (Blueprint $table) => $table->dropColumn('max_ticket_price_minor'));
        }
    }
};
