<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public storefront profile: a short bio and the organizer's social/web links.
 * Only rendered on /organizers/{slug}; hosts edit them in account settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizers', function (Blueprint $table) {
            $table->text('bio')->nullable()->after('business_location');
            $table->json('social_links')->nullable()->after('bio');
        });
    }

    public function down(): void
    {
        Schema::table('organizers', function (Blueprint $table) {
            $table->dropColumn(['bio', 'social_links']);
        });
    }
};
