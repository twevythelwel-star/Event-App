<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-ticket transfers, additive and forward-only:
 * - tickets.holder_* records who a ticket currently belongs to after an individual
 *   transfer; the order keeps its own owner for the tickets that were not moved;
 * - ticket_transfers.ticket_id scopes a transfer to one ticket (null = whole order,
 *   the pre-existing behavior).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('holder_user_id')->nullable()->after('venue_seat_id')->constrained('users')->nullOnDelete();
            $table->string('holder_email', 190)->nullable()->after('holder_user_id');
            $table->string('holder_name', 190)->nullable()->after('holder_email');
            $table->timestamp('transferred_at')->nullable()->after('holder_email');
            $table->index('holder_user_id');
        });

        Schema::table('ticket_transfers', function (Blueprint $table) {
            $table->foreignUuid('ticket_id')->nullable()->after('order_id')->constrained('tickets')->nullOnDelete();
            $table->index(['order_id', 'ticket_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_transfers', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'ticket_id', 'status']);
            $table->dropConstrainedForeignId('ticket_id');
        });

        Schema::table('tickets', function (Blueprint $table) {
            // Index first: SQLite refuses to drop a column that an index still covers.
            $table->dropIndex(['holder_user_id']);
            $table->dropConstrainedForeignId('holder_user_id');
            $table->dropColumn(['holder_email', 'holder_name', 'transferred_at']);
        });
    }
};
