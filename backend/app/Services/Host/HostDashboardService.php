<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Enums\AccountType;
use App\Models\CancellationRequest;
use App\Models\CashPayment;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Checkout\TicketPricing;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\HostComplianceOverview;
use App\Services\PayoutService;
use App\Services\Pricing\RevenueSummary;
use App\Support\Money;
use App\Support\PaymentStatusPresenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the Event Host Command Center: ticketing, kitchen operations, money and worker oversight.
 *
 * Analytics figures (financials, breakdowns, event performance, check-ins) follow the reporting period.
 * Operational queues (payments to review, refunds, cancellations, food prep, unpaid orders) stay unfiltered:
 * a stale pending payment still needs a decision whatever the period.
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

        $periodOrders = $this->inPeriod($orders, 'created_at', $since);
        $periodCash = $this->inPeriod($records->cashPayments, 'created_at', $since);
        $paidOrders = $periodOrders->where('status', 'paid');

        $eventTitles = $records->events->pluck('title', 'id')->all();
        $bufferPercent = $records->operationalRule->food_prep_buffer_percent ?? self::DEFAULT_PREP_BUFFER_PERCENT;
        $kitchen = $this->kitchenPrep($orders, $eventTitles, $bufferPercent);
        $remainingPortions = array_sum(array_column($kitchen['items'], 'remaining'));

        $financials = RevenueSummary::byCurrency($periodOrders, $periodCash);
        $performance = $this->eventPerformance($records->events, $periodOrders);
        $usd = $this->currencyMetrics($periodOrders, $paidOrders, $periodCash, 'USD');
        $usdCharges = $this->chargeTotals($periodOrders->where('currency', 'USD'), 'USD');
        $jmd = $this->currencyMetrics($periodOrders, $paidOrders, $periodCash, 'JMD');
        $settlementSummary = $this->payouts->summaryForOrganizers($scope->organizerIds);

        $cancellationRequests = CancellationRequest::with(['order.event'])->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('status', ['pending', 'approved', 'partially_refunded'])->latest('requested_at')->limit(100)->get();
        // Customer-initiated refund requests awaiting (or recently past) organizer review.
        $refundRequests = RefundRequest::with(['order.event' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('status', [RefundRequest::PENDING, RefundRequest::APPROVED])
            ->latest('created_at')->limit(100)->get();

        $upcomingEvents = $this->upcomingEvents($records->events);
        $ticketsRemaining = $this->ticketsRemaining($upcomingEvents);
        $primaryCurrency = isset($financials['USD']) ? 'USD' : (string) (array_key_first($financials) ?: 'USD');

        return [
            'dashboard' => 'Event Host Command Center',
            'host_name' => $user->name,
            'organizer_id' => $scope->tenantId,
            'role_on_event' => $scope->membership->role->value ?? 'owner',
            'total_events' => $records->events->count(),
            'total_orders' => $periodOrders->count(),
            'analytics_days' => $analyticsDays,
            'paid_orders_count' => $paidOrders->count(),
            'pending_verification_count' => $orders->whereIn('status', self::REVIEW_STATUSES)->count(),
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
            'recent_orders' => $orders->take(10),
            'review_orders' => $this->reviewOrders($orders),
            'cancellation_requests' => $cancellationRequests,
            'refund_requests' => $refundRequests,
            'workers' => $records->workers,
            'total_tickets_sold' => $performance['total_tickets_sold'],
            'event_performance' => $performance['by_event'],
            'ticket_sales_by_tier' => $performance['by_tier'],
            'order_status_breakdown' => $this->orderStatusBreakdown($periodOrders),
            'payment_method_breakdown' => $this->paymentMethodBreakdown($periodOrders),
            'settlement_summary' => $settlementSummary,
            'settlements_pending_count' => collect($settlementSummary)->sum('pending_minor') > 0
                ? collect($settlementSummary)->where('pending_minor', '>', 0)->count() : 0,
            // Command-center KPIs
            'unpaid_orders_count' => $orders->whereIn('status', self::UNPAID_STATUSES)->count(),
            'checked_in_count' => $this->inPeriod($orders->whereNotNull('checked_in_at'), 'checked_in_at', $since)->count(),
            'fulfilled_portions' => array_sum(array_column($kitchen['items'], 'collected')),
            'tickets_remaining' => $ticketsRemaining,
            'upcoming_events' => $upcomingEvents->map(fn (Event $e): array => ['event' => $e, 'ts' => $this->startTimestamp($e)])->values(),
            'recent_activity' => $this->recentActivity($orders),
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
     * The records whose $field falls in the reporting period ($since null means all time).
     *
     * @template TRecord of Model
     *
     * @param  Collection<int, TRecord>  $records
     * @return Collection<int, TRecord>
     */
    private function inPeriod(Collection $records, string $field, ?Carbon $since): Collection
    {
        if ($since === null) {
            return $records;
        }

        return $records
            ->where($field, '>=', $since)
            ->values();
    }

    /**
     * Food still to cook per event and item, from settled orders. Package components are counted, not the
     * package lines that group them, and tickets are not food.
     *
     * @param  Collection<int, Order>  $orders
     * @param  array<string, string>  $eventTitles
     * @return array{items: list<array{event: string, item: string, category: ?string, sold: int, collected: int, remaining: int, prep_target: int}>}
     */
    private function kitchenPrep(Collection $orders, array $eventTitles, int $bufferPercent): array
    {
        $settledOrderEvents = $orders->whereIn('status', self::SETTLED_STATUSES)->pluck('event_id', 'id')->all();
        if ($settledOrderEvents === []) {
            return ['items' => []];
        }

        $prep = [];
        foreach (OrderItem::whereIn('order_id', array_keys($settledOrderEvents))->get() as $line) {
            if ($line->ticket_tier_id !== null || $line->category === 'Tickets' || $line->line_type === OrderItem::PACKAGE) {
                continue;
            }
            $eventId = $settledOrderEvents[$line->order_id] ?? '';
            $key = $eventId.'|'.$line->name;
            $prep[$key] ??= ['event' => $eventTitles[$eventId] ?? 'Event', 'item' => $line->name, 'category' => $line->category, 'sold' => 0, 'collected' => 0];
            $prep[$key]['sold'] += (int) $line->quantity;
            $prep[$key]['collected'] += (int) $line->collected_quantity;
        }
        ksort($prep);

        foreach ($prep as $key => $row) {
            $remaining = max(0, $row['sold'] - $row['collected']);
            $prep[$key]['remaining'] = $remaining;
            $prep[$key]['prep_target'] = $this->withBuffer($remaining, $bufferPercent);
        }

        return ['items' => array_values($prep)];
    }

    private function withBuffer(int $portions, int $bufferPercent): int
    {
        return (int) ceil(($portions * (100 + $bufferPercent)) / 100);
    }

    /**
     * Manual payments waiting for the host's decision, oldest first.
     *
     * @param  Collection<int, Order>  $orders
     * @return list<Order>
     */
    private function reviewOrders(Collection $orders): array
    {
        $reviewOrders = $orders->whereIn('status', self::REVIEW_STATUSES)->values()->all();
        usort($reviewOrders, fn (Order $a, Order $b): int => strcmp((string) $a->created_at, (string) $b->created_at));

        return $reviewOrders;
    }

    /**
     * Orders, ticket and food sales and confirmed revenue per event, from real orders and order items.
     *
     * @param  Collection<int, Event>  $events
     * @param  Collection<int, Order>  $orders  orders in the reporting period
     * @return array{by_event: array<string, array<string, int|string>>, by_tier: list<array{event_title: string, tier_name: string, sold: int}>, total_tickets_sold: int}
     */
    private function eventPerformance(Collection $events, Collection $orders): array
    {
        $orderIds = $orders->pluck('id')->all();
        $itemsByOrder = $orderIds !== [] ? OrderItem::whereIn('order_id', $orderIds)->get()->groupBy('order_id') : collect();

        $byEvent = [];
        $byTier = [];
        $totalTicketsSold = 0;

        foreach ($events as $event) {
            $eventOrders = $orders->where('event_id', $event->id);
            $settledOrders = $eventOrders->whereIn('status', self::SETTLED_STATUSES);
            $ticketsSold = 0;
            $foodPortions = 0;

            foreach ($settledOrders as $order) {
                foreach ($itemsByOrder->get($order->id) ?? [] as $line) {
                    if ($line->ticket_tier_id !== null || $line->category === 'Tickets') {
                        $ticketsSold += (int) $line->quantity;
                        $tierKey = $event->id.'|'.($line->ticket_tier_id ?: $line->name);
                        $byTier[$tierKey] ??= ['event_title' => $event->title, 'tier_name' => $line->name, 'sold' => 0];
                        $byTier[$tierKey]['sold'] += (int) $line->quantity;
                    } elseif ($line->line_type !== OrderItem::PACKAGE) {
                        $foodPortions += (int) $line->quantity;
                    }
                }
            }

            $totalTicketsSold += $ticketsSold;
            $currency = $event->currency ?: 'USD';
            $confirmedMinor = (int) $settledOrders->where('currency', $currency)->sum('total_minor')
                + (int) $eventOrders->where('currency', $currency)->where('status', 'partially_paid')->sum('amount_paid_minor');

            $byEvent[$event->id] = [
                'orders_count' => $eventOrders->count(),
                'paid_orders_count' => $settledOrders->count(),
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
     * @param  Collection<int, Order>  $orders
     * @return list<array{label: string, count: int, tone: string, percent: int}>
     */
    private function orderStatusBreakdown(Collection $orders): array
    {
        $groups = [
            ['Verified / Paid', self::SETTLED_STATUSES, 'emerald'],
            ['Awaiting verification', self::REVIEW_STATUSES, 'amber'],
            ['Pending payment / Partial', ['pending', 'awaiting_payment', 'partially_paid'], 'sky'],
            ['Refunded / Cancelled / Rejected', ['refunded', 'cancelled', 'rejected', 'expired'], 'neutral'],
        ];

        return array_map(function (array $group) use ($orders): array {
            $count = $orders->whereIn('status', $group[1])->count();

            return ['label' => $group[0], 'count' => $count, 'tone' => $group[2], 'percent' => $this->percentOf($count, $orders)];
        }, $groups);
    }

    /**
     * Order counts and shares by payment method.
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array{method: string, label: string, count: int, percent: int}>
     */
    private function paymentMethodBreakdown(Collection $orders): array
    {
        return $orders
            ->groupBy(fn (Order $o): string => (string) ($o->method ?: 'other'))
            ->map(fn (Collection $group, string $method): array => [
                'method' => $method,
                'label' => PaymentStatusPresenter::methodLabel($method),
                'count' => $group->count(),
                'percent' => $this->percentOf($group->count(), $orders),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function percentOf(int $count, Collection $orders): int
    {
        return $orders->isEmpty() ? 0 : (int) round(($count / max(1, $orders->count())) * 100);
    }

    /**
     * Money figures in one currency, in major units. Pending manual transfers are never counted as paid.
     *
     * @param  Collection<int, Order>  $orders  orders in the reporting period
     * @param  Collection<int, Order>  $paidOrders  paid orders in the reporting period
     * @param  Collection<int, CashPayment>  $cashPayments  cash payments in the reporting period
     * @return array{gross: float, verified: float, confirmed: float, pending: float, forecast: float, refunds: float, cash: float, settled: float|int}
     */
    private function currencyMetrics(Collection $orders, Collection $paidOrders, Collection $cashPayments, string $currency): array
    {
        $major = fn (int $minor): float => Money::ofMinor($minor, $currency)->toMajorNumber();
        $inCurrency = $orders->where('currency', $currency);
        $partlyPaid = $inCurrency->where('status', 'partially_paid');
        $paidMinor = (int) $paidOrders->where('currency', $currency)->sum('total_minor');

        $confirmed = $major($paidMinor + (int) $partlyPaid->sum('amount_paid_minor'));
        $pending = $major(
            (int) $inCurrency->whereIn('status', self::PENDING_PAYMENT_STATUSES)->sum('total_minor')
            + (int) $partlyPaid->sum(fn (Order $o): int => max(0, (int) $o->total_minor - (int) $o->amount_paid_minor))
        );
        $refunds = $major((int) $inCurrency->where('status', 'refunded')->sum('total_minor'));

        return [
            'gross' => $major((int) $inCurrency->sum('total_minor')),
            'verified' => $major($paidMinor),
            'confirmed' => $confirmed,
            'pending' => $pending,
            'forecast' => $confirmed + $pending,
            'refunds' => $refunds,
            'cash' => $major((int) $cashPayments->where('currency', $currency)->sum('amount_minor')),
            'settled' => max(0, $confirmed - $refunds),
        ];
    }

    /**
     * Fees and taxes charged on $orders in $currency, in major units.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{fee: float, tax: float}
     */
    private function chargeTotals(Collection $orders, string $currency): array
    {
        $total = fn (string $type): float => Money::ofMinor((int) OrderCharge::whereIn('order_id', $orders->pluck('id'))
            ->where('currency', $currency)
            ->where('type', $type)
            ->sum('amount_minor'), $currency)->toMajorNumber();

        return ['fee' => $total('fee'), 'tax' => $total('tax')];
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

        foreach ($events as $event) {
            $tiers = is_array($event->ticket_tiers) ? $event->ticket_tiers : [];
            if ($tiers === []) {
                continue;
            }
            $soldByTier = TicketPricing::soldByTier($event);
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
     * @param  Collection<int, Order>  $orders  newest first
     * @return Collection<int, array{ts: int, at: mixed, label: string, detail: string, event_id: string}>
     */
    private function recentActivity(Collection $orders): Collection
    {
        $timestamp = fn (mixed $time): int => $time ? Carbon::parse($time)->getTimestamp() : 0;
        $activity = collect();

        foreach ($orders->take(40) as $order) {
            $activity->push([
                'ts' => $timestamp($order->created_at),
                'at' => $order->created_at,
                'label' => "Order {$order->order_number} · {$order->customer_name}",
                'detail' => PaymentStatusPresenter::label((string) $order->status),
                'event_id' => $order->event_id,
            ]);
        }
        foreach ($orders->whereNotNull('checked_in_at') as $order) {
            $activity->push([
                'ts' => $timestamp($order->checked_in_at),
                'at' => $order->checked_in_at,
                'label' => "Checked in · {$order->customer_name}",
                'detail' => "Order {$order->order_number}",
                'event_id' => $order->event_id,
            ]);
        }

        return $activity->sortByDesc('ts')->take(8)->values();
    }
}
