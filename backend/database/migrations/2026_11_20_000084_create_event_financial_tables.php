<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Event-level financials: budgeted/planned vs actual expenses, and the
     * pre-publish profitability plan (venue/food/staff/marketing costs against
     * expected ticket and food revenue).
     */
    public function up(): void
    {
        Schema::create('event_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('organizer_id', 36)->index();
            $table->uuid('event_id')->index();
            $table->string('category', 32); // venue, food_supplies, staff, marketing, vendor, insurance, other
            $table->string('payee')->nullable();
            $table->string('description');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('expense_on');
            $table->string('status', 16)->default('planned'); // planned, paid
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'status']);
        });

        Schema::create('event_financial_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->unique();
            $table->char('currency', 3);
            $table->unsignedBigInteger('venue_cost_minor')->default(0);
            $table->unsignedBigInteger('food_cost_minor')->default(0);
            $table->unsignedBigInteger('staff_cost_minor')->default(0);
            $table->unsignedBigInteger('marketing_cost_minor')->default(0);
            $table->unsignedBigInteger('other_cost_minor')->default(0);
            $table->unsignedInteger('expected_tickets')->nullable();
            $table->unsignedBigInteger('expected_ticket_revenue_minor')->default(0);
            $table->unsignedBigInteger('expected_food_revenue_minor')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_financial_plans');
        Schema::dropIfExists('event_expenses');
    }
};
