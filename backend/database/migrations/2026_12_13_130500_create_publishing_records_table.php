<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publishing records: one row per publish attempt against an external channel. `publishable` is a
 * morph so any content type (social posts today) can record deliveries; `provider`/`provider_reference`
 * are only ever populated by a real integration confirming success — never assumed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publishing_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->nullOnDelete();
            $table->morphs('publishable');                  // App\Models\SocialPost | …
            $table->string('channel', 30);
            $table->string('status', 20)->index();          // queued | publishing | published | failed
            $table->string('provider', 60)->nullable();
            $table->string('provider_reference', 160)->nullable();
            $table->json('response')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publishing_records');
    }
};
