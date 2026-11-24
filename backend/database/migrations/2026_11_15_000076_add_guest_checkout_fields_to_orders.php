<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guest checkout: orders placed without an account carry the buyer's contact details
 * and a hashed, expiring access token that powers the guest order-tracking pages.
 * The raw token is never stored — only its SHA-256 hash, like the ticket token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_guest_order')->default(false)->after('user_id');
            $table->string('guest_email', 190)->nullable()->after('email');
            $table->string('guest_name', 120)->nullable()->after('guest_email');
            $table->string('guest_phone', 32)->nullable()->after('guest_name');
            $table->string('guest_token_hash', 64)->nullable()->after('guest_phone');
            $table->timestamp('guest_token_expires_at')->nullable()->after('guest_token_hash');

            $table->index(['is_guest_order', 'guest_email'], 'orders_guest_email_idx');
            $table->index('guest_token_hash', 'orders_guest_token_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_guest_email_idx');
            $table->dropIndex('orders_guest_token_idx');
            $table->dropColumn([
                'is_guest_order',
                'guest_email',
                'guest_name',
                'guest_phone',
                'guest_token_hash',
                'guest_token_expires_at',
            ]);
        });
    }
};
