<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Individual admission tickets, additive and forward-only:
 * - one row per ticket unit on a ticket order line, each with its own tok_ credential;
 * - token_hash stores only the SHA-256 of the raw token; token_encrypted holds the
 *   AES-encrypted raw token so the attendee ticket page can render its QR without
 *   ever persisting the plaintext token;
 * - checked_in_* records per-ticket admission so a group order can be admitted
 *   partially (one ticket now, the rest later);
 * - venue_seat_id optionally binds a ticket to a chosen seat.
 * Orders placed before this table existed simply have no ticket rows and continue
 * to be admitted through the order-level credential.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignUuid('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->string('ticket_tier_id', 64)->nullable();
            $table->unsignedSmallInteger('serial')->default(1);
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted')->nullable();
            $table->foreignUuid('venue_seat_id')->nullable()->constrained('venue_seats')->nullOnDelete();
            $table->json('restrictions')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('check_in_request_id', 64)->nullable();
            $table->timestamps();

            $table->index(['order_id', 'checked_in_at']);
            $table->index('order_item_id');
            $table->index('venue_seat_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
