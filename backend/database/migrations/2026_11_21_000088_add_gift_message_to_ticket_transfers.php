<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_transfers', function (Blueprint $table) {
            $table->text('message')->nullable()->after('to_email'); // optional gift note shown to the recipient
        });
    }

    public function down(): void
    {
        Schema::table('ticket_transfers', fn (Blueprint $table) => $table->dropColumn('message'));
    }
};
