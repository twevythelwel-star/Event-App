<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Event-day safety layer: emergency profiles (contacts, assembly points,
     * procedures), supervisor announcements with acknowledgements, and the
     * staff incident log. Supplements — never replaces — emergency services.
     */
    public function up(): void
    {
        Schema::create('event_emergency_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->unique();
            $table->string('organizer_id', 36)->index();
            $table->json('contacts')->nullable();        // [{name, role, phone}]
            $table->json('assembly_points')->nullable(); // [{label, note}]
            $table->text('plan')->nullable();            // evacuation & medical procedures
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('event_emergency_announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('organizer_id', 36)->index();
            $table->uuid('event_id')->index();
            $table->string('severity', 16);   // info, watch, warning, critical
            $table->string('title');
            $table->text('message');
            $table->string('audience', 16)->default('all'); // all, staff, attendees
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_id', 'created_at']);
        });

        Schema::create('event_emergency_acks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('announcement_id')->constrained('event_emergency_announcements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('acked_at')->useCurrent();

            $table->unique(['announcement_id', 'user_id']);
        });

        Schema::create('event_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('organizer_id', 36)->index();
            $table->uuid('event_id')->index();
            $table->string('type', 24);       // medical, security, fire, lost_child, weather, other
            $table->string('severity', 16)->default('watch'); // info, watch, warning, critical
            $table->string('location')->nullable();
            $table->text('description');
            $table->foreignId('reported_by')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('open'); // open, resolved
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_incidents');
        Schema::dropIfExists('event_emergency_acks');
        Schema::dropIfExists('event_emergency_announcements');
        Schema::dropIfExists('event_emergency_profiles');
    }
};
