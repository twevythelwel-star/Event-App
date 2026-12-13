<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historical source references: where an image really came from — a museum archive, a photographer,
 * a historical society, the organizer's own archive. Any stored image (event media, a library photo,
 * or an event's flyer) can point at any number of references; `image_role` says which image of an
 * event a reference belongs to when the image itself is not a media row (the flyer lives on `events`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_source_references', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->nullOnDelete();
            $table->morphs('imageable');                    // App\Models\EventMedia | LibraryPhoto | Event (flyer)
            $table->string('image_role', 30)->nullable();   // flyer | cover | gallery | venue | library — needed when imageable is an Event
            $table->string('kind', 30)->default('other');    // archive | museum | photographer | historical_society | organizer_archive | publisher | other
            $table->string('title', 200);
            $table->string('credit', 200)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('licence', 160)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_source_references');
    }
};
