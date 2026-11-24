<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side ledger of offline (provisional) gate scans reported by scanner devices.
 *
 * Each row is keyed by the device-generated client_scan_id so sync batches are idempotent:
 * a retried upload of the same provisional scan resolves to the same row and never
 * double-admits. The table stores token HASHES only — raw tok_... tokens are never
 * transmitted or persisted by the offline pipeline (see docs/eventbite-offline-scanning-security.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_scan_queue', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Device-generated idempotency key (UUID) — unique so replays dedupe.
            $table->string('client_scan_id', 64)->unique();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 64)->nullable();
            $table->string('manifest_version', 64)->nullable();
            // SHA-256 hex of the presented ticket token (never the raw token).
            $table->string('token_hash', 64)->index();
            // When the device says the scan happened (provisional), vs when the server reconciled it.
            $table->timestamp('client_scanned_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            // pending | applied | replayed | conflict | rejected | error
            $table->string('status', 24)->default('pending')->index();
            // e.g. offline_duplicate_conflict, offline_revocation_conflict, invalid_ticket
            $table->string('resolution', 48)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_scan_queue');
    }
};
