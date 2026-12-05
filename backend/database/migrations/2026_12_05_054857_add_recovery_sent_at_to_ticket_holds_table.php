<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ticket_holds', function (Blueprint $table) {
            // Abandoned-cart recovery: when the one "you left tickets behind" email went out.
            $table->timestamp('recovery_sent_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ticket_holds', function (Blueprint $table) {
            $table->dropColumn('recovery_sent_at');
        });
    }
};
