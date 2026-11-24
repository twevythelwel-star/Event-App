<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Organizer subscriptions: a signed-in customer follows an organizer and is
     * notified (subject to their notification preferences) when that organizer
     * publishes a new event.
     */
    public function up(): void
    {
        Schema::create('organizer_follows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('organizer_id', 36)->index();
            $table->timestamps();

            $table->unique(['user_id', 'organizer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizer_follows');
    }
};
