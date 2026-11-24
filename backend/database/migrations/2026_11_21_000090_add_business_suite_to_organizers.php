<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizers', function (Blueprint $table) {
            // Business Suite entitlement: gates the portfolio business-management
            // hub. Self-serve for now; subscription billing can attach to this flag.
            $table->boolean('business_suite_enabled')->default(false)->after('status');
            $table->timestamp('business_suite_since')->nullable()->after('business_suite_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('organizers', fn (Blueprint $table) => $table->dropColumn(['business_suite_enabled', 'business_suite_since']));
    }
};
