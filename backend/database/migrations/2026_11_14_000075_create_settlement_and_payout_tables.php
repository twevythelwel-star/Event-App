<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment/settlement transparency: what the platform owes each organizer, when it is
 * eligible, which fees were taken and which payout carried it.
 *
 * - payouts: one row per scheduled disbursement run for an organizer and currency.
 * - settlements: one row per succeeded processor payment, carrying gross, fees, net and
 *   the dates the funds become eligible and are expected to arrive.
 * - fee_breakdowns: the itemised platform / processing / conversion fees behind each
 *   settlement's net amount, frozen when the settlement is recorded.
 *
 * Cash and manual payments never appear here: that money is already in the host's hands.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payouts')) {
            Schema::create('payouts', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
                $table->string('status', 24)->default('scheduled'); // scheduled, processing, completed, failed, cancelled
                $table->string('schedule', 16)->default('weekly');  // daily, weekly, monthly
                $table->string('method', 32)->default('bank_transfer');
                $table->unsignedBigInteger('gross_minor')->default(0);
                $table->unsignedBigInteger('fees_minor')->default(0);
                $table->unsignedBigInteger('net_minor')->default(0);
                $table->string('currency', 3);
                $table->date('scheduled_for');
                $table->timestamp('initiated_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('provider_reference', 128)->nullable();
                $table->string('failure_reason', 255)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['organizer_id', 'status']);
                $table->index(['status', 'scheduled_for']);
            });
        }

        if (! Schema::hasTable('settlements')) {
            Schema::create('settlements', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('payment_id')->unique()->constrained('payments')->cascadeOnDelete();
                $table->foreignUuid('payout_id')->nullable()->constrained('payouts')->nullOnDelete();
                $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
                $table->foreignUuid('event_id')->nullable()->constrained('events')->nullOnDelete();
                $table->string('status', 24)->default('pending'); // pending, processing, completed, cancelled
                $table->unsignedBigInteger('gross_amount_minor');
                $table->unsignedBigInteger('fees_minor')->default(0);
                $table->unsignedBigInteger('net_amount_minor');
                $table->string('currency', 3);
                $table->timestamp('eligible_at')->nullable();   // when the payout delay has passed
                $table->timestamp('expected_payout_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('provider_settlement_reference', 128)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['organizer_id', 'status']);
                $table->index(['status', 'eligible_at']);
            });
        }

        if (! Schema::hasTable('fee_breakdowns')) {
            Schema::create('fee_breakdowns', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('settlement_id')->constrained('settlements')->cascadeOnDelete();
                $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
                $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
                $table->string('category', 40); // platform_fee, payment_processing_fee, currency_conversion_fee, other
                $table->string('label', 120);
                $table->unsignedBigInteger('basis_minor')->default(0);
                $table->unsignedInteger('rate_bp')->nullable();
                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 3);
                $table->timestamps();

                $table->index(['settlement_id', 'category']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_breakdowns');
        Schema::dropIfExists('settlements');
        Schema::dropIfExists('payouts');
    }
};
