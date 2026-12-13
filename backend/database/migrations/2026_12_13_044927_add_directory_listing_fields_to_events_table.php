<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attributed directory listings (decision 0015): real public events EventBite lists but does not host or sell.
 * listing_source tells them apart from hosted events; the attribution columns say who runs the event, where the
 * facts came from and when they were checked. Nothing here turns commerce on: a directory event has no ticket tiers
 * and EventPurchaseEligibility refuses it.
 */
return new class extends Migration
{
    private const SOURCE_INDEX = 'events_listing_source_verification_idx';

    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->string('listing_source', 16)->default('hosted')->after('visibility');
            $table->string('directory_id', 120)->nullable()->unique()->after('listing_source');
            $table->string('verification', 16)->nullable()->after('directory_id');
            $table->string('directory_status', 16)->nullable()->after('verification');
            $table->string('expected_period', 120)->nullable()->after('directory_status');
            $table->string('source_organizer_name')->nullable();
            $table->string('source_organizer_url', 2048)->nullable();
            $table->string('official_url', 2048)->nullable();
            $table->string('external_ticket_url', 2048)->nullable();
            $table->json('source_urls')->nullable();
            $table->string('description_source_url', 2048)->nullable();
            $table->integer('source_price_min_minor')->nullable();
            $table->integer('source_price_max_minor')->nullable();
            $table->string('source_price_currency', 3)->nullable();
            $table->string('source_price_url', 2048)->nullable();
            $table->string('artwork_url', 2048)->nullable();
            $table->string('artwork_license', 120)->nullable();
            $table->string('artwork_terms_url', 2048)->nullable();
            $table->date('verified_on')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->index(['listing_source', 'verification'], self::SOURCE_INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropIndex(self::SOURCE_INDEX);
            $table->dropUnique(['directory_id']);
            $table->dropColumn([
                'listing_source', 'directory_id', 'verification', 'directory_status', 'expected_period',
                'source_organizer_name', 'source_organizer_url', 'official_url', 'external_ticket_url', 'source_urls',
                'description_source_url', 'source_price_min_minor', 'source_price_max_minor', 'source_price_currency',
                'source_price_url', 'artwork_url', 'artwork_license', 'artwork_terms_url', 'verified_on', 'claimed_at',
            ]);
        });
    }
};
