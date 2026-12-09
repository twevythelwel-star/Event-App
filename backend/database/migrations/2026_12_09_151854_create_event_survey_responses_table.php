<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Post-event NPS surveys: one private answer per order (0–10 score plus an optional comment), and when the
     * survey was sent so each order is asked once.
     */
    public function up(): void
    {
        Schema::create('event_survey_responses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('score');
            $table->text('comment')->nullable();
            // The come-back code issued for the organizer's next event, if there was one.
            $table->foreignUuid('reengagement_discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'score']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('survey_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('survey_requested_at');
        });
        Schema::dropIfExists('event_survey_responses');
    }
};
