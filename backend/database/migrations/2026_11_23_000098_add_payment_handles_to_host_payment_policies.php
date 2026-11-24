<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured payout destinations for the manual transfer methods. The free-text
 * *_instructions fields stay for extra guidance ("put your order number in the
 * memo"); the handle is the unambiguous "send it here" value shown to buyers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_payment_policies', function (Blueprint $table) {
            $table->string('cashapp_handle', 64)->nullable()->after('cash_app_instructions');
            $table->string('zelle_handle', 128)->nullable()->after('zelle_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('host_payment_policies', function (Blueprint $table) {
            $table->dropColumn(['cashapp_handle', 'zelle_handle']);
        });
    }
};
