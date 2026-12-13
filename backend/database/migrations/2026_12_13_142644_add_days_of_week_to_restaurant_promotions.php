<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring weekly specials: a promotion can name the weekdays it runs on
 * (e.g. "Friday fish fry"), independent of its optional date window.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_promotions', function (Blueprint $table) {
            $table->json('days_of_week')->nullable()->after('ends_on');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_promotions', function (Blueprint $table) {
            $table->dropColumn('days_of_week');
        });
    }
};
