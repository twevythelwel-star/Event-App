<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Host-defined intake at checkout, additive and forward-only:
 * - events.registration_questions: JSON list of {id, label, type, required, options?}
 *   the buyer answers when placing an order;
 * - events.waiver_text: optional waiver the buyer must accept before ordering;
 * - orders.registration_answers / waiver_accepted_at: the frozen record of what
 *   each buyer agreed to (answers are stored per order, never re-validated later).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->json('registration_questions')->nullable()->after('languages');
            $table->text('waiver_text')->nullable()->after('registration_questions');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->json('registration_answers')->nullable()->after('dietary_requirements');
            $table->timestamp('waiver_accepted_at')->nullable()->after('registration_answers');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['registration_answers', 'waiver_accepted_at']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['registration_questions', 'waiver_text']);
        });
    }
};
