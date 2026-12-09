<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventExpense;
use App\Models\EventFinancialPlan;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\VendorApplication;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Per-event profitability: budget plans (pre-publish calculator), actual
 * expenses, and a profit & loss statement built from real orders, charges and
 * recorded expenses. Every figure comes from database records — nothing is
 * estimated or fabricated.
 */
class HostEventFinancesController extends Controller
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    public function index(Request $request, string $event): View
    {
        $eventModel = $this->event($request, $event);
        $currency = $eventModel->currency ?: 'USD';

        $plan = EventFinancialPlan::where('event_id', $eventModel->id)->first();
        $expenses = EventExpense::where('event_id', $eventModel->id)->latest('expense_on')->latest()->get();

        return view('host.event-finances', [
            'event' => $eventModel,
            'currency' => $currency,
            'plan' => $plan,
            'calculator' => $plan ? $this->calculator($plan, $currency) : null,
            'expenses' => $expenses,
            'expenseTotals' => $this->expenseTotals($expenses),
            'pnl' => $this->profitAndLoss($eventModel),
            'vendorSales' => $this->vendorSales($eventModel),
        ]);
    }

    public function savePlan(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);

        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'venue_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'food_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'staff_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'marketing_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'other_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'expected_tickets' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'expected_ticket_revenue' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'expected_food_revenue' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // Inputs are major units; storage is minor units (cents).
        $minor = fn ($key) => (int) round(((float) ($data[$key] ?? 0)) * 100);

        EventFinancialPlan::updateOrCreate(
            ['event_id' => $eventModel->id],
            [
                'currency' => strtoupper($data['currency']),
                'venue_cost_minor' => $minor('venue_cost'),
                'food_cost_minor' => $minor('food_cost'),
                'staff_cost_minor' => $minor('staff_cost'),
                'marketing_cost_minor' => $minor('marketing_cost'),
                'other_cost_minor' => $minor('other_cost'),
                'expected_tickets' => $data['expected_tickets'] ?? null,
                'expected_ticket_revenue_minor' => $minor('expected_ticket_revenue'),
                'expected_food_revenue_minor' => $minor('expected_food_revenue'),
                'notes' => $data['notes'] ?? null,
            ]
        );

        return redirect()->route('host.events.finances', $eventModel->id)
            ->with('success', 'Profitability plan saved.');
    }

    public function storeExpense(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);

        $data = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(EventExpense::CATEGORIES))],
            'payee' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:190'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'currency' => ['required', 'string', 'size:3'],
            'expense_on' => ['required', 'date', 'before_or_equal:today'],
            'status' => ['required', 'in:'.implode(',', EventExpense::STATUSES)],
        ]);

        EventExpense::create([
            'organizer_id' => $eventModel->organizer_id,
            'event_id' => $eventModel->id,
            'category' => $data['category'],
            'payee' => $data['payee'] ?? null,
            'description' => $data['description'],
            'amount_minor' => (int) round(((float) $data['amount']) * 100),
            'currency' => strtoupper($data['currency']),
            'expense_on' => $data['expense_on'],
            'status' => $data['status'],
            'created_by' => $request->user()->id,
        ]);

        AuditLogService::log(
            action: 'event_expense_recorded',
            targetEntity: 'event_expenses',
            targetId: $eventModel->id,
            details: "Expense of {$data['currency']} {$data['amount']} ({$data['category']}) recorded for event \"{$eventModel->title}\".",
            actor: $request->user(),
            organizerId: $eventModel->organizer_id,
            eventId: $eventModel->id,
        );

        return redirect()->route('host.events.finances', $eventModel->id)
            ->with('success', 'Expense recorded.');
    }

    public function destroyExpense(Request $request, string $event, string $expense): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $row = EventExpense::where('event_id', $eventModel->id)->findOrFail($expense);

        // Paid expenses are financial records — they can be corrected by recording
        // a new entry, not silently deleted. Planned rows may be removed.
        abort_if($row->status === 'paid', 422, 'Paid expenses cannot be deleted; record an adjustment instead.');

        $row->delete();

        return redirect()->route('host.events.finances', $eventModel->id)
            ->with('success', 'Planned expense removed.');
    }

    public function export(Request $request, string $event): StreamedResponse
    {
        $eventModel = $this->event($request, $event);
        $pnl = $this->profitAndLoss($eventModel);
        $expenses = EventExpense::where('event_id', $eventModel->id)->orderBy('expense_on')->get();

        return response()->streamDownload(function () use ($eventModel, $pnl, $expenses) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Event', $eventModel->title]);
            fputcsv($out, ['Generated', now()->toDateTimeString()]);
            fputcsv($out, []);
            fputcsv($out, ['Profit & loss', 'Amount']);
            foreach ($pnl as $currency => $rows) {
                fputcsv($out, [$currency.' — profit & loss statement']);
                foreach ($rows as $label => $minor) {
                    fputcsv($out, [$label, $minor]);
                }
                fputcsv($out, []);
            }
            fputcsv($out, ['Expenses']);
            fputcsv($out, ['Date', 'Category', 'Payee', 'Description', 'Status', 'Currency', 'Amount (minor)']);
            foreach ($expenses as $e) {
                fputcsv($out, [
                    $e->expense_on->toDateString(), $e->categoryLabel(), $e->payee,
                    $e->description, $e->status, $e->currency, $e->amount_minor,
                ]);
            }
            fclose($out);
        }, 'pnl-'.$eventModel->id.'-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv']);
    }

    private function event(Request $request, string $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), $event);
    }

    /** Break-even/profit maths for the pre-publish calculator. */
    private function calculator(EventFinancialPlan $plan, string $fallbackCurrency): array
    {
        $currency = $plan->currency ?: $fallbackCurrency;
        $cost = $plan->totalCostMinor();
        $revenue = $plan->expectedRevenueMinor();
        $avgPrice = $plan->averageTicketPriceMinor();

        return [
            'currency' => $currency,
            'total_cost' => $cost,
            'expected_revenue' => $revenue,
            'expected_profit' => $plan->expectedProfitMinor(),
            'break_even_tickets' => $plan->breakEvenTickets(),
            'average_ticket_price' => $avgPrice,
            'loss_projected' => $cost > $revenue && $revenue > 0 || ($revenue === 0 && $cost > 0),
            'format' => fn (int $minor) => Money::formatMinor($minor, $currency),
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, EventExpense>  $expenses
     * @return array<string, array{paid: int, planned: int, count: int}>
     */
    private function expenseTotals(\Illuminate\Database\Eloquent\Collection $expenses): array
    {
        $totals = [];
        foreach ($expenses as $e) {
            $key = $e->currency;
            $totals[$key] ??= ['paid' => 0, 'planned' => 0, 'count' => 0];
            $totals[$key][$e->status === 'paid' ? 'paid' : 'planned'] += (int) $e->amount_minor;
            $totals[$key]['count']++;
        }

        return $totals;
    }

    /**
     * Profit & loss per currency, from real orders, order charges and recorded
     * expenses. Mirrors the financialReport formulas so figures reconcile.
     *
     * @return array<string, array<string, int>>
     */
    private function profitAndLoss(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->get(['id', 'status', 'currency', 'total_minor', 'refunded_minor']);
        $currencies = $orders->pluck('currency')->filter()->unique()->values();
        foreach (EventExpense::where('event_id', $event->id)->distinct()->pluck('currency') as $c) {
            if (! $currencies->contains($c)) {
                $currencies->push($c);
            }
        }
        if ($currencies->isEmpty()) {
            $currencies = collect([$event->currency ?: 'USD']);
        }

        $orderIds = $orders->pluck('id');
        $charges = $orderIds->isEmpty() ? collect() : OrderCharge::whereIn('order_id', $orderIds)->get(['order_id', 'currency', 'kind', 'amount_minor']);
        $orderCurrency = $orders->keyBy('id')->map->currency;

        $result = [];
        foreach ($currencies as $currency) {
            $curOrders = $orders->where('currency', $currency);
            $settled = $curOrders->whereIn('status', self::SETTLED);
            $curOrderIds = $settled->pluck('id');

            $gross = (int) $settled->sum('total_minor');
            $refunds = (int) $curOrders->sum('refunded_minor');
            $pending = (int) $curOrders->whereIn('status', ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment', 'partially_paid'])->sum('total_minor');

            $curCharges = $charges->filter(fn ($c) => ($orderCurrency[$c->order_id] ?? null) === $currency);
            $fees = (int) $curCharges->whereIn('kind', ['platform_fee', 'host_fee'])->sum('amount_minor');
            $taxes = (int) $curCharges->where('kind', 'tax')->sum('amount_minor');

            $expensesPaid = (int) EventExpense::where('event_id', $event->id)->where('currency', $currency)->where('status', 'paid')->sum('amount_minor');
            $expensesPlanned = (int) EventExpense::where('event_id', $event->id)->where('currency', $currency)->where('status', 'planned')->sum('amount_minor');

            // Net revenue mirrors financialReport: gross − fees − taxes − refunds.
            $netRevenue = $gross - $fees - $taxes - $refunds;

            $result[$currency] = [
                'gross_revenue' => $gross,
                'ticket_revenue' => $this->lineRevenue($curOrderIds, 'ticket'),
                'food_revenue' => $this->lineRevenue($curOrderIds, 'food'),
                'refunds' => $refunds,
                'platform_fees' => $fees,
                'taxes' => $taxes,
                'net_revenue' => $netRevenue,
                'expenses_paid' => $expensesPaid,
                'expenses_planned' => $expensesPlanned,
                'net_profit' => $netRevenue - $expensesPaid,
                'pending_revenue' => $pending,
            ];
        }

        return $result;
    }

    /**
     * Per-vendor sales performance: units sold, revenue and collection progress,
     * grouped by the vendor_assignment snapshot frozen onto each order line.
     * Joined to approved vendor applications so payout/contract status shows too.
     */
    private function vendorSales(Event $event): array
    {
        $settledIds = Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->whereIn('status', self::SETTLED)->pluck('id');
        if ($settledIds->isEmpty()) {
            return [];
        }

        $rows = OrderItem::whereIn('order_id', $settledIds)->whereNotNull('vendor_assignment')->where('vendor_assignment', '!=', '')
            ->selectRaw('vendor_assignment, SUM(quantity) as units, SUM(line_total_minor) as revenue_minor, SUM(collected_quantity) as collected')
            ->groupBy('vendor_assignment')->orderByDesc('revenue_minor')->toBase()->get();

        $applications = VendorApplication::where('event_id', $event->id)->where('status', 'approved')->get()->keyBy('business_name');

        return $rows->map(function ($row) use ($applications) {
            $app = $applications->first(fn ($a) => strcasecmp((string) $a->business_name, (string) $row->vendor_assignment) === 0);

            return [
                'name' => (string) $row->vendor_assignment,
                'units' => (int) $row->units,
                'revenue_minor' => (int) $row->revenue_minor,
                'collected' => (int) $row->collected,
                'collection_rate' => (int) $row->units > 0 ? (int) round(((int) $row->collected / (int) $row->units) * 100) : 0,
                'payout_status' => $app?->payout_status,
                'contract_status' => $app?->contract_status,
                'matched' => $app !== null,
            ];
        })->all();
    }

    /**
     * Revenue attributable to ticket vs food order lines for settled orders.
     *
     * @param  Collection<int, string>  $orderIds
     */
    private function lineRevenue(Collection $orderIds, string $kind): int
    {
        if ($orderIds->isEmpty()) {
            return 0;
        }

        $query = OrderItem::whereIn('order_id', $orderIds);
        if ($kind === 'ticket') {
            return (int) (clone $query)->where(fn ($q) => $q->whereNotNull('ticket_tier_id')->orWhere('category', 'Tickets'))->sum('line_total_minor');
        }

        return (int) (clone $query)->whereNotNull('menu_item_id')->where('line_type', '!=', OrderItem::PACKAGE)->sum('line_total_minor');
    }
}
