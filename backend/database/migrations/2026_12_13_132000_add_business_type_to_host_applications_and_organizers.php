<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The business type a host declares on application (one of App\Enums\BusinessType) and the type
 * carried onto the organizer it provisions, so every event and storefront inherits the
 * classification.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_applications', function (Blueprint $table) {
            $table->string('business_type', 40)->nullable()->index()->after('business_entity_type');
        });
        Schema::table('organizers', function (Blueprint $table) {
            $table->string('business_type', 40)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('host_applications', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
        Schema::table('organizers', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
    }
};
