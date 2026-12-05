<?php

declare(strict_types=1);

use App\Services\Checkout\TicketTierCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            if (! Schema::hasColumn('events', 'faqs')) {
                $table->json('faqs')->nullable()->after('virtual_access_instructions');
            }
            if (! Schema::hasColumn('events', 'show_attendee_count')) {
                $table->boolean('show_attendee_count')->default(true)->after('faqs');
            }
            if (! Schema::hasColumn('events', 'min_ticket_price_minor')) {
                $table->unsignedInteger('min_ticket_price_minor')->nullable()->index()->after('ticket_tiers');
            }
            if (! Schema::hasColumn('events', 'has_free_tier')) {
                $table->boolean('has_free_tier')->default(false)->index()->after('min_ticket_price_minor');
            }
        });

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'utm_source')) {
                $table->string('utm_source', 120)->nullable()->index()->after('affiliate_id');
            }
            if (! Schema::hasColumn('orders', 'utm_medium')) {
                $table->string('utm_medium', 120)->nullable()->after('utm_source');
            }
            if (! Schema::hasColumn('orders', 'utm_campaign')) {
                $table->string('utm_campaign', 160)->nullable()->index()->after('utm_medium');
            }
            if (! Schema::hasColumn('orders', 'utm_content')) {
                $table->string('utm_content', 160)->nullable()->after('utm_campaign');
            }
            if (! Schema::hasColumn('orders', 'referrer_host')) {
                $table->string('referrer_host', 190)->nullable()->after('utm_content');
            }
            if (! Schema::hasColumn('orders', 'hold_reminder_sent_at')) {
                $table->timestamp('hold_reminder_sent_at')->nullable()->after('reservation_expires_at');
            }
        });

        if (! Schema::hasTable('event_inquiries')) {
            Schema::create('event_inquiries', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('event_id', 64)->index();
                $table->string('organizer_id', 64)->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('sender_name', 120);
                $table->string('sender_email', 190);
                $table->string('subject', 160);
                $table->text('message');
                $table->string('ip_address', 45)->nullable();
                $table->string('status', 32)->default('sent');
                $table->timestamps();
            });
        }

        // Backfill indexed min_ticket_price_minor and has_free_tier on existing events.
        DB::table('events')->select(['id', 'currency', 'ticket_tiers'])->orderBy('id')->chunk(100, function ($rows): void {
            foreach ($rows as $row) {
                $tiers = is_string($row->ticket_tiers) ? json_decode($row->ticket_tiers, true) : (array) ($row->ticket_tiers ?? []);
                if (! is_array($tiers)) {
                    continue;
                }
                $currency = strtoupper((string) ($row->currency ?: 'USD'));
                $minMinor = null;
                $hasFree = false;
                foreach ($tiers as $tier) {
                    if (! is_array($tier) || ($tier['isActive'] ?? $tier['is_active'] ?? true) === false || ($tier['visibility'] ?? 'public') !== 'public') {
                        continue;
                    }
                    $minor = TicketTierCatalog::priceMinorFor($tier, $currency);
                    if ($minor === null) {
                        continue;
                    }
                    if ($minor === 0) {
                        $hasFree = true;
                    }
                    $minMinor = $minMinor === null ? $minor : min($minMinor, $minor);
                }
                DB::table('events')->where('id', $row->id)->update([
                    'min_ticket_price_minor' => $minMinor,
                    'has_free_tier' => $hasFree,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_inquiries');

        // Indexes go first: SQLite refuses to drop a column that an index still covers.
        $indexes = [
            'orders' => ['orders_utm_source_index', 'orders_utm_campaign_index'],
            'events' => ['events_min_ticket_price_minor_index', 'events_has_free_tier_index'],
        ];
        foreach ($indexes as $tableName => $names) {
            foreach ($names as $index) {
                if (Schema::hasIndex($tableName, $index)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($index));
                }
            }
        }

        Schema::table('orders', function (Blueprint $table): void {
            $cols = array_filter(
                ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'referrer_host', 'hold_reminder_sent_at'],
                fn (string $c) => Schema::hasColumn('orders', $c)
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('events', function (Blueprint $table): void {
            $cols = array_filter(
                ['faqs', 'show_attendee_count', 'min_ticket_price_minor', 'has_free_tier'],
                fn (string $c) => Schema::hasColumn('events', $c)
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
