<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Vendor operations: contract tracking, insurance expiry, payout
     * reconciliation and uploaded compliance documents (stored as JSON
     * references; files live on the private disk).
     */
    public function up(): void
    {
        Schema::table('vendor_applications', function (Blueprint $table) {
            $table->string('contract_status', 20)->default('not_required')->after('fee_status'); // not_required, sent, signed, expired
            $table->string('contract_reference')->nullable()->after('contract_status');
            $table->date('insurance_expires_at')->nullable()->after('contract_reference');
            $table->string('payout_status', 20)->default('not_due')->after('insurance_expires_at'); // not_due, settled
            $table->unsignedBigInteger('payout_amount_minor')->default(0)->after('payout_status');
            $table->string('payout_reference')->nullable()->after('payout_amount_minor');
            $table->timestamp('payout_settled_at')->nullable()->after('payout_reference');
            $table->json('documents')->nullable()->after('payout_settled_at');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_applications', function (Blueprint $table) {
            $table->dropColumn([
                'contract_status', 'contract_reference', 'insurance_expires_at',
                'payout_status', 'payout_amount_minor', 'payout_reference',
                'payout_settled_at', 'documents',
            ]);
        });
    }
};
