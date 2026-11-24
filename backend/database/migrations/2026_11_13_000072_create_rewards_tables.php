<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_points', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('points_balance')->default(0);
            $table->unsignedInteger('lifetime_points')->default(0);
            $table->timestamp('points_expire_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reward_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('points'); // positive = earned, negative = spent/expired
            $table->string('type', 32); // purchase, attendance, referral, early_purchase, campaign, redemption, expiration, adjustment
            $table->string('reference_id', 128)->nullable();
            $table->uuid('campaign_id')->nullable();
            $table->uuid('reward_id')->nullable();
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'type', 'reference_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('referral_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('code', 24)->unique();
            $table->unsignedInteger('uses_count')->default(0);
            $table->unsignedInteger('rewards_given')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('reward_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('host_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('organizer_id')->nullable()->index();
            $table->uuid('event_id')->nullable()->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('points_reward');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('rewards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('host_id')->nullable()->constrained('users')->nullOnDelete(); // null = platform catalog
            $table->uuid('organizer_id')->nullable()->index();
            $table->uuid('campaign_id')->nullable()->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type', 24)->default('perk'); // discount, perk, merchandise
            $table->unsignedInteger('points_cost');
            $table->unsignedInteger('inventory')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('reward_redemptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('reward_id')->constrained('rewards')->cascadeOnDelete();
            $table->uuid('order_id')->nullable()->index();
            $table->uuid('campaign_id')->nullable();
            $table->unsignedInteger('points_spent');
            $table->string('status', 24)->default('completed'); // completed, fulfilled, cancelled
            $table->timestamp('redeemed_at');
            $table->timestamps();

            $table->index(['user_id', 'redeemed_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('referred_by_user_id')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->string('referred_by_code', 24)->nullable()->after('referred_by_user_id');
            $table->index('referred_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['referred_by_user_id']);
            $table->dropConstrainedForeignId('referred_by_user_id');
            $table->dropColumn('referred_by_code');
        });

        Schema::dropIfExists('reward_redemptions');
        Schema::dropIfExists('rewards');
        Schema::dropIfExists('reward_campaigns');
        Schema::dropIfExists('referral_codes');
        Schema::dropIfExists('reward_transactions');
        Schema::dropIfExists('user_points');
    }
};
