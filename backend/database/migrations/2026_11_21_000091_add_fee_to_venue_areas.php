<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_areas', function (Blueprint $table) {
            $table->unsignedInteger('fee_minor')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('venue_areas', function (Blueprint $table) {
            $table->dropColumn('fee_minor');
        });
    }
};
