<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Image provenance: every stored promotional image records what kind of image it is
 * (AI-generated, historical photograph, organizer-supplied artwork or licensed third-party media),
 * where it came from and — for generated artwork — how it was made. Applies to event gallery/cover
 * media and to the event flyer, which lives in columns on `events`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_media', function (Blueprint $table) {
            $table->string('provenance', 30)->default('unknown')->index(); // ai_generated | historical_photo | organizer_supplied | licensed_third_party | unknown
            $table->string('provenance_detail', 255)->nullable();           // e.g. generator/model, photographer or stock library
            $table->string('source_url', 500)->nullable();
            $table->string('licence', 160)->nullable();
            $table->json('generation_meta')->nullable();                    // prompt/model/parameters for AI-generated images
        });

        Schema::table('events', function (Blueprint $table) {
            $table->string('flyer_provenance', 30)->nullable()->index();
            $table->string('flyer_provenance_detail', 255)->nullable();
            $table->string('flyer_source_url', 500)->nullable();
            $table->string('flyer_licence', 160)->nullable();
            $table->json('flyer_generation_meta')->nullable();
        });

        // Demo flyers already carry the "AI-generated promotional artwork" alt-text label; record it as provenance.
        DB::table('events')->where('flyer_alt_text', 'like', 'AI-generated%')->update(['flyer_provenance' => 'ai_generated']);
    }

    public function down(): void
    {
        Schema::table('event_media', function (Blueprint $table) {
            $table->dropIndex(['provenance']);
            $table->dropColumn(['provenance', 'provenance_detail', 'source_url', 'licence', 'generation_meta']);
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['flyer_provenance']);
            $table->dropColumn(['flyer_provenance', 'flyer_provenance_detail', 'flyer_source_url', 'flyer_licence', 'flyer_generation_meta']);
        });
    }
};
