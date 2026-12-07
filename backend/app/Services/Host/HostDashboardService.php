<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Enums\AccountType;
use App\Models\CancellationRequest;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Checkout\TicketPricing;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\HostComplianceOverview;
use App\Services\PayoutService;
use App\Services\Pricing\RevenueSummary;
use App\Support\Money;
use App\Support\PaymentStatusPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the Event Host Command Center: ticketing, kitchen operations, money and worker oversight.
 *
 * Analytics figures (financials, breakdowns, event performance, check-ins) follow the reporting period.
 * Operational queues (payments to review, refunds, cancellations, food prep, unpaid orders) stay unfiltered:
 * a stale pending payment still needs a decision whatever the period.
 *
 * Totals are added up by the database (HostDashboardOrders); only the orders the page lists are loaded.
 *
 * @phpstan-import-type OrderGroup from HostDashboardOrders
 * @phpstan-import-type SettledLine from HostDashboardOrders
 * @phpstan-import-type CashTotal from HostDashboardOrders
 */
final class HostDashboardService
{
    /** Reporting periods in days; 0 means all time. */
    public const ANALYTICS_PERIODS = [0, 7, 30, 90, 365];

    /** Order statuses whose money has settled with the host. */
    private const SETTLED_STATUSES = ['paid', 'partially_refunded'];

    /** Manual payments waiting for the host's decision. */
    private const REVIEW_STATUSES = ['payment_submitted', 'under_verification'];

    /** Statuses counted as pending money in the currency figures. */
    private const PENDING_PAYMENT_STATUSES = ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment'];

    /** Orders that still owe money. */
    private const UNPAID_STATUSES = ['awaiting_payment', 'pending', 'payment_submitted', 'under_verification', 'partially_paid'];

    /** Default extra food prepared on top of what is sold, when the organizer has no operational rule. */
    private const DEFAULT_PREP_BUFFER_PERCENT = 10;

    /** Orders listed under "Recent orders". */
    private const RECENT_ORDERS = 10;

    /** Newest orders considered for the activity timeline. */
    private const ACTIVITY_ORDERS = 40;

    /** Entries in the activity timeline. */
    private const ACTIVITY_ENTRIES = 8;

    public function __construct(
        private readonly PayoutService $payouts,
        private readonly HostComplianceOverview $compliance,
    ) {}

    /** The requested reporting period, or all time (0) when it is not one of the offered periods. */
    public static function analyticsPeriod(mixed $days): int
    {
        $days = (int) $days;

        return in_array($days, self::ANALYTICS_PERIODS, true) ? $days : 0;
    }

    /**
     * Every figure the dashboard view and its JSON form show. The keys are the view's variables.
     *
     * @return array<string, mixed>
     */
    public function build(User $user, HostDashboardScope $scope, int $analyticsDays): array
    {
        $records = HostDashboardRecords::load($scope);
        $orders = $records->orders;
        $since = $analyticsDays > 0 ? now()->subDays($analyticsDays)->startOfDay() : null;

        // Totals come from the database; with no period the all-time figures are the period's.
        $groups = $orders->groups($since);
        $statusCounts = $since === null ? $this->ordersByStatus($groups) : $orders->statusCounts();
        $cash = $orders->cashTotals($since);
        $settledLines = $orders->settledLines($since, self::SETTLED_STATUSES);
        $allSettledLines = $since === null ? $settledLines : $orders->settledLines(null, self::SETTLED_STATUSES);

        $eventTitles = $records->events->pluck('title', 'id')->all();
        $bufferPercent = $records->operationalRule->food_prep_buffer_percent ?? self::DEFAULT_PREP_BUFFER_PERCENT;
        $kitchen = $this->kitchenPrep($allSettledLines, $eventTitles, $bufferPercent);
        $remainingPortions = array_sum(array_column($kitchen['items'], 'remaining'));

        $financials = RevenueSummary::fromTotals($this->revenueTotals($groups, $cash));
        $performance = $this->eventPerformance($records->events, $groups, $settledLines);
        $usd = $this->currencyMetrics($groups, $cash, 'USD');
        $usdCharges = $this->chargeTotals($orders->ids($since, 'USD'), 'USD');
        $jmd = $this->currencyMetrics($groups, $cash, 'JMD');
        $settlementSummary = $this->payouts->summaryForOrganizers($scope->organizerIds);

        $cancellationRequests = CancellationRequest::with(['order.event'])->whereIn('order_id', $orders->ids())
            ->whereIn('status', ['pending', 'approved', 'partially_refunded'])->latest('requested_at')->limit(100)->get();
        // Customer-initiated refund requests awaiting (or recently past) organizer review.
        $refundRequests = RefundRequest::with(['order.event' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereIn('order_id', $orders->ids())
            ->whereIn('status', [RefundRequest::PENDING, RefundRequest::APPROVED])
            ->latest('created_at')->limit(100)->get();
        $newestOrders = $orders->newest(self::ACTIVITY_ORDERS);

        $upcomingEvents = $this->upcomingEvents($records->events);
        $ticketsRemaining = $this->ticketsRemaining($upcomingEvents);
        $primaryCurrency = isset($financials['USD']) ? 'USD' : (string) (array_key_first($financials) ?: 'USD');

        return [
            'dashboard' => 'Event Host Command Center',
            'host_name' => $user->name,
            'organizer_id' => $scope->tenantId,
            'role_on_event' => $scope->membership->role->value ?? 'owner',
            'total_events' => $records->events->count(),
            'total_orders' => (int) $groups->sum('orders'),
            'analytics_days' => $analyticsDays,
            'paid_orders_count' => (int) $groups->where('status', 'paid')->sum('orders'),
            'pending_verification_count' => $this->countIn($statusCounts, self::REVIEW_STATUSES),
            'financials' => $financials,
            // USD financial metrics
            'gross_volume_usd' => $usd['gross'],
            'verified_payments_usd' => $usd['verified'],
            'confirmed_payments_usd' => $usd['confirmed'],
            'pending_payments_usd' => $usd['pending'],
            'forecast_revenue_usd' => $usd['forecast'],
            'refunds_total_usd' => $usd['refunds'],
            'cash_received_usd' => $usd['cash'],
            'settled_funds_usd' => $usd['settled'],
            'fees_usd' => $usdCharges['fee'],
            'taxes_usd' => $usdCharges['tax'],
            // Net amount: gross less fees, taxes and refunds.
            'net_usd' => max(0, $usd['gross'] - $usdCharges['fee'] - $usdCharges['tax'] - $usd['refunds']),
            // Legacy JMD financial metrics
            'cash_receipts_total' => $jmd['cash'],
            'gross_volume_jmd' => $jmd['gross'],
            'verified_payments_jmd' => $jmd['verified'],
            'confirmed_payments_jmd' => $jmd['confirmed'],
            'pending_payments_jmd' => $jmd['pending'],
            'forecast_revenue_jmd' => $jmd['forecast'],
            'refunds_total_jmd' => $jmd['refunds'],
            'settled_funds_jmd' => $jmd['settled'],
            // Food and staff
            'sold_portions' => array_sum(array_column($kitchen['items'], 'sold')),
            'prep_with_buffer' => $records->operationalRule
                ? $records->operationalRule->calculatePrepForecast($remainingPortions)
                : $this->withBuffer($remainingPortions, $bufferPercent),
            'buffer_percent' => $bufferPercent,
            'prep_items' => $kitchen['items'],
            'active_workers_count' => $records->workers->where('is_active', true)->count(),
            'events' => $records->events,
            'recent_orders' => $newestOrders->take(self::RECENT_ORDERS),
            'review_orders' => $orders->inStatuses(self::REVIEW_STATUSES)->all(),
            'cancellation_requests' => $cancellationRequests,
            'refund_requests' => $refundRequests,
            // Orders whose refund goes back through the payment provider: no manual refund recording for those.
            'cancellation_provider_paid' => $this->providerPaidOrderIds($cancellationRequests),
            'workers' => $records->workers,
            'total_tickets_sold' => $performance['total_tickets_sold'],
            'event_performance' => $performance['by_event'],
            'ticket_sales_by_tier' => $performance['by_tier'],
            'order_status_breakdown' => $this->orderStatusBreakdown($groups),
            'payment_method_breakdown' => $this->paymentMethodBreakdown($groups),
            'settlement_summary' => $settlementSummary,
            'settlements_pending_count' => collect($settlementSummary)->sum('pending_minor') > 0
                ? collect($settlementSummary)->where('pending_minor', '>', 0)->count() : 0,
            // Command-center KPIs
            'unpaid_orders_count' => $this->countIn($statusCounts, self::UNPAID_STATUSES),
            'checked_in_count' => $orders->checkedInCount($since),
            'fulfilled_portions' => array_sum(array_column($kitchen['items'], 'collected')),
            'tickets_remaining' => $ticketsRemaining,
            'upcoming_events' => $upcomingEvents->map(fn (Event $e): array => ['event' => $e, 'ts' => $this->startTimestamp($e)])->values(),
            'recent_activity' => $this->recentActivity($newestOrders, $orders->latestCheckIns(self::ACTIVITY_ENTRIES)),
            'pending_refund_count' => $refundRequests->where('status', RefundRequest::PENDING)->count(),
            'pending_cancellation_count' => $cancellationRequests->where('status', 'pending')->count(),
            // Headline revenue: USD when present, otherwise the first currency with money.
            'primary_currency' => $primaryCurrency,
            'primary_revenue' => $financials[$primaryCurrency]['received']['formatted'] ?? '—',
            'event_titles' => $eventTitles,
            // Compliance and verification summary for the host's own account (the full page is host.compliance).
            'compliance' => $user->hasRole(AccountType::EVENT_HOST) ? $this->compliance->for($user) : null,
        ];
    }

    /**
     * Orders per status, from the period's groups.
     *
     * @param  Collection<int, OrderGroup>  $groups
     * @return array<string, int>
     */
    private function ordersByStatus(Collection $groups): array
    {
        $counts = [];
        foreach ($groups as $group) {
            $counts[(string) $group->status] = ($counts[(string) $group->status] ?? 0) + $group->orders;
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $statusCounts
     * @param  list<string>  $statuses
     */
    private function countIn(array $statusCounts, array $statuses): int
    {
        return array_sum(array_intersect_key($statusCounts, array_flip($statuses)));
    }

    /**
     * Per-currency totals for RevenueSummary, currencies in the order they were first seen going from the newest
     * order (then the newest cash receipt) back.
     *
     * @param  Collection<int, OrderGroup>  $groups
     * @param  Collection<int, CashTotal>  $cash
     * @return array<string, array{gross: int, received: int, pending: int, refunded: int, cash: int}>
     */
    private function revenueTotals(Collection $groups, Collection $cash): array
    {
        $blank = ['gross' => 0, 'received' => 0, 'pending' => 0, 'refunded' => 0, 'cash' => 0];
        $totals = [];

        foreach ($groups->sortByDesc('latest_at') as $group) {
            $currency = strtoupper((string) ($group->currency ?? ''));
            if ($currency === '') {
                continue;
            }
            $t = $totals[$currency] ?? $blank;
            $t['gross'] += $group->total_minor;
            $t['received'] += $group->paid_minor;
            $t['refunded'] += $group->refunded_minor;
            if (in_array($group->status, RevenueSummary::OPEN_STATUSES, true)) {
                $t['pending'] += $group->open_minor;
            }
            $totals[$currency] = $t;
        }
        foreach ($cash->sortByDesc('latest_at') as $row) {
            $currency = strtoupper((string) ($row->currency ?? ''));
            if ($currency === '') {
                continue;
            }
            $t = $totals[$currency] ?? $blank;
            $t['cash'] += $row->amount_minor;
            $totals[$currency] = $t;
        }

        return $totals;
    }

    /**
     * Food still to cook per event and item, from settled orders. Package components are counted, not the
     * package lines that group them, and tickets are not food.
     *
     * @param  Collection<int, SettledLine>  $lines  HostDashboardOrders::settledLines(), all time
     * @param  array<string, string>  $eventTitles
     * @return array{items: list<array{event: string, item: string, category: ?string, sold: int, collected: int, remaining: int, prep_target: int}>}
     */
    private function kitchenPrep(Collection $lines, array $eventTitles, int $bufferPercent): array
    {
        $prep = [];
        foreach ($lines->sortByDesc('latest_at') as $line) {
            if ($this->isTicketLine($line) || $line->line_type === OrderItem::PACKAGE) {
                continue;
            }
            $key = $line->event_id.'|'.$line->name;
            $prep[$key] ??= ['event' => $eventTitles[$line->event_id] ?? 'Event', 'item' => $line->name, 'category' => $line->category, 'sold' => 0, 'collected' => 0];
            $prep[$key]['sold'] += $line->quantity;
            $prep[$key]['collected'] += $line->collected;
        }
        ksort($prep);

        foreach ($prep as $key => $row) {
            $remaining = max(0, $row['sold'] - $row['collected']);
            $prep[$key]['remaining'] = $remaining;
            $prep[$key]['prep_target'] = $this->withBuffer($remaining, $bufferPercent);
        }

        return ['items' => array_values($prep)];
    }

    /** @param  SettledLine  $line */
    private function isTicketLine(object $line): bool
    {
        return $line->ticket_tier_id !== null || $line->category === 'Tickets';
    }

    private function withBuffer(int $portions, int $bufferPercent): int
    {
        return (int) ceil(($portions * (100 + $bufferPercent)) / 100);
    }

    /**
     * Orders, ticket and food sales and confirmed revenue per event, in the reporting period.
     *
     * @param  Collection<int, Event>  $events
     * @param  Collection<int, OrderGroup>  $groups  HostDashboardOrders::groups() for the period
     * @param  Collection<int, SettledLine>  $lines  HostDashboardOrders::settledLines() for the period
     * @return array{by_event: array<string, array<string, int|string>>, by_tier: list<array{event_title: string, tier_name: string, sold: int}>, total_tickets_sold: int}
     */
    private function eventPerformance(Collection $events, Collection $groups, Collection $lines): array
    {
        $linesByEvent = $lines->sortByDesc('latest_at')->groupBy('event_id');
        $byEvent = [];
        $byTier = [];
        $totalTicketsSold = 0;

        foreach ($events as $event) {
            $eventGroups = $groups->where('event_id', $event->id);
            $settled = $eventGroups->whereIn('status', self::SETTLED_STATUSES);
            $ticketsSold = 0;
            $foodPortions = 0;

            foreach ($linesByEvent->get((string) $event->id) ?? [] as $line) {
                if ($this->isTicketLine($line)) {
                    $ticketsSold += $line->quantity;
                    $tierKey = $event->id.'|'.($line->ticket_tier_id ?: $line->name);
                    $byTier[$tierKey] ??= ['event_title' => $event->title, 'tier_name' => $line->name, 'sold' => 0];
                    $byTier[$tierKey]['sold'] += $line->quantity;
                } elseif ($line->line_type !== OrderItem::PACKAGE) {
                    $foodPortions += $line->quantity;
                }
            }

            $totalTicketsSold += $ticketsSold;
            $currency = $event->currency ?: 'USD';
            $confirmedMinor = (int) $settled->where('currency', $currency)->sum('total_minor')
                + (int) $eventGroups->where('currency', $currency)->where('status', 'partially_paid')->sum('paid_minor');

            $byEvent[$event->id] = [
                'orders_count' => (int) $eventGroups->sum('orders'),
                'paid_orders_count' => (int) $settled->sum('orders'),
                'tickets_sold' => $ticketsSold,
                'food_portions' => $foodPortions,
                'confirmed_revenue_formatted' => Money::formatMinor($confirmedMinor, $currency),
            ];
        }

        return ['by_event' => $byEvent, 'by_tier' => array_values($byTier), 'total_tickets_sold' => $totalTicketsSold];
    }

    /**
     * Order counts and shares by status group.
     *
     * @param  Collection<int, OrderGroup>  $groups
     * @return list<array{label: string, count: int, tone: string, percent: int}>
     */
    private function orderStatusBreakdown(Collection $groups): array
    {
        $statusGroups = [
            ['Verified / Paid', self::SETTLED_STATUSES, 'emerald'],
            ['Awaiting verification', self::REVIEW_STATUSES, 'amber'],
            ['Pending payment / Partial', ['pending', 'awaiting_payment', 'partially_paid'], 'sky'],
            ['Refunded / Cancelled / Rejected', ['refunded', 'cancelled', 'rejected', 'expired'], 'neutral'],
        ];
        $total = (int) $groups->sum('orders');

        return array_map(function (array $group) use ($groups, $total): array {
            $count = (int) $groups->whereIn('status', $group[1])->sum('orders');

            return ['label' => $group[0], 'count' => $count, 'tone' => $group[2], 'percent' => $this->percentOf($count, $total)];
        }, $statusGroups);
    }

    /**
     * Order counts and shares by payment method, methods in the order they were first seen from the newest order.
     *
     * @param  Collection<int, OrderGroup>  $groups
     * @return list<array{method: string, label: string, count: int, percent: int}>
     */
    private function paymentMethodBreakdown(Collection $groups): array
    {
        $total = (int) $groups->sum('orders');
        $counts = [];
        foreach ($groups->sortByDesc('latest_at') as $group) {
            $method = (string) ($group->method ?: 'other');
            $counts[$method] = ($counts[$method] ?? 0) + $group->orders;
        }

        $rows = [];
        foreach ($counts as $method => $count) {
            $method = (string) $method;
            $rows[] = [
                'method' => $method,
                'label' => PaymentStatusPresenter::methodLabel($method),
                'count' => $count,
                'percent' => $this->percentOf($count, $total),
            ];
        }

        return $rows;
    }

    private function percentOf(int $count, int $total): int
    {
        return $total === 0 ? 0 : (int) round(($count / $total) * 100);
    }

    /**
     * Money figures in one currency, in major units. Pending manual transfers are never counted as paid.
     *
     * @param  Collection<int, OrderGroup>  $groups  HostDashboardOrders::groups() for the period
     * @param  Collection<int, CashTotal>  $cash  HostDashboardOrders::cashTotals() for the period
     * @return array{gross: float, verified: float, confirmed: float, pending: float, forecast: float, refunds: float, cash: float, settled: float|int}
     */
    private function currencyMetrics(Collection $groups, Collection $cash, string $currency): array
    {
        $major = fn (int $minor): float => Money::ofMinor($minor, $currency)->toMajorNumber();
        $inCurrency = $groups->where('currency', $currency);
        $sum = fn (array $statuses, string $field): int => (int) $inCurrency->whereIn('status', $statuses)->sum($field);
        $paidMinor = $sum(['paid'], 'total_minor');

        $confirmed = $major($paidMinor + $sum(['partially_paid'], 'paid_minor'));
        $pending = $major($sum(self::PENDING_PAYMENT_STATUSES, 'total_minor') + $sum(['partially_paid'], 'open_minor'));
        $refunds = $major($sum(['refunded'], 'total_minor'));

        return [
            'gross' => $major((int) $inCurrency->sum('total_minor')),
            'verified' => $major($paidMinor),
            'confirmed' => $confirmed,
            'pending' => $pending,
            'forecast' => $confirmed + $pending,
            'refunds' => $refunds,
            'cash' => $major((int) $cash->where('currency', $currency)->sum('amount_minor')),
            'settled' => max(0, $confirmed - $refunds),
        ];
    }

    /**
     * Fees and taxes charged in $currency on the orders $orderIds selects, in major units.
     *
     * @param  Builder<Order>  $orderIds  a query selecting order ids
     * @return array{fee: float, tax: float}
     */
    private function chargeTotals(Builder $orderIds, string $currency): array
    {
        $byKind = OrderCharge::whereIn('order_id', $orderIds)
            ->where('currency', $currency)
            ->whereIn('kind', [...OrderCharge::FEE_KINDS, OrderCharge::TAX_KIND])
            ->groupBy('kind')
            ->selectRaw('kind, SUM(amount_minor) as total_minor')
            ->pluck('total_minor', 'kind');
        $major = fn (int $minor): float => Money::ofMinor($minor, $currency)->toMajorNumber();

        return [
            'fee' => $major((int) $byKind->only(OrderCharge::FEE_KINDS)->sum()),
            'tax' => $major((int) ($byKind[OrderCharge::TAX_KIND] ?? 0)),
        ];
    }

    /**
     * Ids of the listed cancellations' orders that were paid through a payment provider (refunds go back through the
     * provider, never recorded by hand).
     *
     * @param  Collection<int, CancellationRequest>  $cancellations
     * @return list<string>
     */
    private function providerPaidOrderIds(Collection $cancellations): array
    {
        if ($cancellations->isEmpty()) {
            return [];
        }

        return Payment::whereIn('order_id', $cancellations->pluck('order_id')->unique())
            ->where('status', Payment::SUCCEEDED)
            ->distinct()
            ->pluck('order_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }

    /**
     * Up to six published events from today on, soonest first; when none lie ahead, the six earliest.
     *
     * @param  Collection<int, Event>  $events
     * @return Collection<int, Event>
     */
    private function upcomingEvents(Collection $events): Collection
    {
        $published = $events->filter(fn (Event $e): bool => $e->status === 'published')->values();
        $today = strtotime('today');

        $upcoming = $published
            ->map(fn (Event $e): array => ['event' => $e, 'ts' => $this->startTimestamp($e)])
            ->filter(fn (array $row): bool => $row['ts'] !== null && $row['ts'] >= $today)
            ->sortBy('ts')->take(6)->pluck('event')->values();

        return $upcoming->isEmpty()
            ? $published->sortBy(fn (Event $e): ?int => $this->startTimestamp($e))->take(6)->values()
            : $upcoming;
    }

    private function startTimestamp(Event $event): ?int
    {
        return $event->starts_at?->getTimestamp()
            ?? ($event->event_date_iso ? (strtotime((string) $event->event_date_iso) ?: null) : null);
    }

    /**
     * Tickets left on sale across $events: public tier capacity minus settled sales, or null when no tier has a
     * limit. Checkout holds last minutes and are intentionally not subtracted.
     *
     * @param  Collection<int, Event>  $events
     */
    private function ticketsRemaining(Collection $events): ?int
    {
        $remaining = 0;
        $limited = false;
        $ticketed = $events->filter(fn (Event $event): bool => is_array($event->ticket_tiers) && $event->ticket_tiers !== []);
        $soldByEvent = TicketPricing::soldByTierForEvents($ticketed->map(fn (Event $event): string => (string) $event->id)->values()->all());

        foreach ($ticketed as $event) {
            $tiers = $event->ticket_tiers;
            $soldByTier = $soldByEvent[(string) $event->id] ?? [];
            foreach ($tiers as $tier) {
                if (! is_array($tier) || ($tier['isActive'] ?? true) === false || ($tier['visibility'] ?? 'public') !== 'public') {
                    continue;
                }
                $capacity = TicketTierCatalog::available($tier);
                if ($capacity === null) {
                    continue;
                }
                $limited = true;
                $remaining += max(0, $capacity - (int) ($soldByTier[(string) ($tier['id'] ?? '')] ?? 0));
            }
        }

        return $limited ? $remaining : null;
    }

    /**
     * The newest orders and gate check-ins merged into one timeline (eight entries).
     *
     * @param  Collection<int, Order>  $newestOrders  newest first
     * @param  Collection<int, Order>  $latestCheckIns  the most recent check-ins: enough for the timeline, whatever the orders
     * @return Collection<int, array{ts: int, at: mixed, label: string, detail: string, event_id: string}>
     */
    private function recentActivity(Collection $newestOrders, Collection $latestCheckIns): Collection
    {
        $timestamp = fn (mixed $time): int => $time ? Carbon::parse($time)->getTimestamp() : 0;
        $activity = collect();

        foreach ($newestOrders as $order) {
            $activity->push([
                'ts' => $timestamp($order->created_at),
                'at' => $order->created_at,
                'label' => "Order {$order->order_number} · {$order->customer_name}",
                'detail' => PaymentStatusPresenter::label((string) $order->status),
                'event_id' => $order->event_id,
            ]);
        }
        // Newest order first, as the orders are, so entries at the same moment keep that order.
        foreach ($latestCheckIns->sortByDesc(fn (Order $order): int => $timestamp($order->created_at)) as $order) {
            $activity->push([
                'ts' => $timestamp($order->checked_in_at),
                'at' => $order->checked_in_at,
                'label' => "Checked in · {$order->customer_name}",
                'detail' => "Order {$order->order_number}",
                'event_id' => $order->event_id,
            ]);
        }

        return $activity->sortByDesc('ts')->take(self::ACTIVITY_ENTRIES)->values();
    }
}
