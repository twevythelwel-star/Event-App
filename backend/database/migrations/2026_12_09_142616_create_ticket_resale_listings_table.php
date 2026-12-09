<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Official face-value resale: a ticket holder who can no longer go lists one ticket; it is offered only to the
     * event's waitlist, at the official price, and the seller is refunded what they paid once it sells.
     *
     * status: listed → offered (held for the next waitlisted buyer) → pending (their order placed) → sold;
     *         or cancelled by the seller. Offered/pending fall back to listed if the buyer lets it go.
     */
    public function up(): void
    {
        Schema::create('ticket_resale_listings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->uuid('event_id');
            $table->foreignUuid('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->foreignUuid('seller_order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('seller_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('ticket_tier_id', 64);
            $table->unsignedBigInteger('face_value_minor');
            $table->char('currency', 3);
            $table->string('status', 16)->default('listed');
            $table->uuid('waitlist_entry_id')->nullable();
            $table->uuid('buyer_order_id')->nullable();
            $table->timestamp('offer_expires_at')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->uuid('refund_request_id')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'ticket_tier_id', 'status']);
            $table->index(['ticket_id', 'status']);
            $table->index('buyer_order_id');
            $table->index('waitlist_entry_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_resale_listings');
    }
};
