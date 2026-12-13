<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mandatory record of an administrator's event removal: who removed it, when, under which
 * category, the written explanation, and the status the event had beforehand. Cleared on restore;
 * the audit log keeps the permanent history either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('completed_at');
            $table->unsignedBigInteger('removed_by')->nullable()->after('removed_at');
            $table->string('removal_category', 40)->nullable()->after('removed_by');
            $table->text('removal_explanation')->nullable()->after('removal_category');
            $table->string('status_before_removal', 20)->nullable()->after('removal_explanation');
            $table->index('removed_at');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['removed_at']);
            $table->dropColumn(['removed_at', 'removed_by', 'removal_category', 'removal_explanation', 'status_before_removal']);
        });
    }
};
