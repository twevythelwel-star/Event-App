<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Competitive-feature tables:
 *
 * - event_widgets / widget_events: embeddable event widgets and their impression/click analytics.
 * - search_logs: every faceted discovery search (query, filters, result count) for search analytics.
 * - google_wallet_passes: Google Wallet objects issued for orders (object id + lifecycle).
 * - refund_requests: customer-initiated refund requests with a host approval workflow.
 * - organizers.stripe_*: Stripe Connect account linkage for destination charges and payouts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizers', function (Blueprint $table) {
            if (! Schema::hasColumn('organizers', 'stripe_account_id')) {
                $table->string('stripe_account_id', 64)->nullable()->after('payment_settings');
            }
            if (! Schema::hasColumn('organizers', 'stripe_connect_status')) {
                $table->string('stripe_connect_status', 24)->nullable()->after('stripe_account_id'); // onboarding, enabled, restricted, disabled
            }
            if (! Schema::hasColumn('organizers', 'stripe_connect_updated_at')) {
                $table->timestamp('stripe_connect_updated_at')->nullable()->after('stripe_connect_status');
            }
        });

        if (! Schema::hasTable('event_widgets')) {
            Schema::create('event_widgets', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
                $table->string('type', 32)->default('event_card'); // event_card, ticket_button, banner
                $table->json('config')->nullable(); // theme, accent, show_price, show_date, size
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['event_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('widget_events')) {
            Schema::create('widget_events', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignUuid('widget_id')->nullable()->constrained('event_widgets')->nullOnDelete();
                $table->string('type', 24); // embed_view, impression, click, calendar_add
                $table->string('referrer', 255)->nullable();
                $table->string('visitor_hash', 64)->nullable();
                $table->timestamps();

                $table->index(['event_id', 'type', 'created_at']);
            });
        }

        if (! Schema::hasTable('search_logs')) {
            Schema::create('search_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('query', 191)->nullable();
                $table->json('filters')->nullable();
                $table->unsignedInteger('results_count')->default(0);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('session_hash', 64)->nullable();
                $table->timestamps();

                $table->index(['created_at']);
                $table->index(['query']);
            });
        }

        if (! Schema::hasTable('google_wallet_passes')) {
            Schema::create('google_wallet_passes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('class_id', 191);
                $table->string('object_id', 191)->unique();
                $table->string('status', 24)->default('active'); // active, voided
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();

                $table->index(['order_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('refund_requests')) {
            Schema::create('refund_requests', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
                $table->unsignedBigInteger('amount_minor')->nullable(); // null = full outstanding paid amount
                $table->string('currency', 3);
                $table->text('reason');
                $table->string('status', 24)->default('pending'); // pending, approved, denied, completed, cancelled
                $table->text('decision_reason')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('provider_reference', 128)->nullable(); // processor refund id when one was executed
                $table->timestamps();

                $table->index(['order_id', 'status']);
                $table->index(['organizer_id', 'status']);
                $table->index(['user_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_requests');
        Schema::dropIfExists('google_wallet_passes');
        Schema::dropIfExists('search_logs');
        Schema::dropIfExists('widget_events');
        Schema::dropIfExists('event_widgets');
        Schema::table('organizers', function (Blueprint $table) {
            foreach (['stripe_account_id', 'stripe_connect_status', 'stripe_connect_updated_at'] as $column) {
                if (Schema::hasColumn('organizers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
