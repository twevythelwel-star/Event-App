<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Community fundraising: an optional goal shown against donation (custom-amount) items. */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedBigInteger('fundraising_goal_minor')->nullable()->after('food_max_orders');
            $table->string('fundraising_label', 160)->nullable()->after('fundraising_goal_minor');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['fundraising_goal_minor', 'fundraising_label']);
        });
    }
};
