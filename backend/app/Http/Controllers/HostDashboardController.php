<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Models\CancellationRequest;
use App\Models\CashPayment;
use App\Models\DataExportLog;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payout;
use App\Models\RefundRequest;
use App\Models\Reward;
use App\Models\Settlement;
use App\Services\AttendeeDataExportService;
use App\Services\CancellationService;
use App\Services\CashLedgerService;
use App\Services\Checkout\TicketPricing;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\HostComplianceOverview;
use App\Services\EventManagementService;
use App\Services\PayoutService;
use App\Services\Pricing\RevenueSummary;
use App\Services\RewardService;
use App\Services\SettlementService;
use App\Services\TenantContext;
use App\Support\Money;
use App\Support\PaymentStatusPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HostDashboardController extends Controller
{
    /**
     * Event Host Dashboard Overview: Ticketing, Kitchen Operations & Worker Oversight.
     */
    public function index(Request $request): JsonResponse|View|RedirectResponse
    {
        $user = $request->user();

        // Enforce role authorization: must be approved Event Host or System Admin
        if (! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'You must be an approved Event Host to access the Host Command Center.',
                ], 403);
            }

            return redirect()->route('attendee.dashboard')->with('error', 'You must apply and be approved as an Event Host to access the Host Dashboard.');
        }

        $tenantId = TenantContext::id();

        // Enforce ownership: user must have membership on this organizer or be system admin
        $membership = null;
        if ($tenantId) {
            $membership = OrganizerUser::where('organizer_id', $tenantId)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();
        }

        if ($tenantId && ! $membership && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'You are not authorized to access this event organizer workspace.',
                ], 403);
            }
            abort(403, 'You are not authorized to access this event organizer workspace.');
        }

        // Scope every query to organizers this user belongs to. Without a tenant context, a host sees all of
        // their own organizers, never the whole platform; only a system administrator sees everything.
        if ($tenantId) {
            $organizerIds = [$tenantId];
        } elseif ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $organizerIds = null;
        } else {
            $organizerIds = OrganizerUser::where('user_id', $user->id)
                ->where('is_active', true)
                ->pluck('organizer_id')
                ->toArray();
            if (count($organizerIds) === 1) {
                $tenantId = $organizerIds[0];
                $membership = OrganizerUser::where('organizer_id', $tenantId)->where('user_id', $user->id)->where('is_active', true)->first();
            }
        }

        $eventsQuery = Event::withoutGlobalScopes()->whereNull('deleted_at');
        $ordersQuery = Order::withoutGlobalScopes()->whereNull('deleted_at');
        $cashQuery = CashPayment::withoutGlobalScopes();
        $workersQuery = EventWorkerAssignment::withoutGlobalScopes();

        if ($organizerIds !== null) {
            $eventsQuery->whereIn('organizer_id', $organizerIds);
            $ordersQuery->whereIn('organizer_id', $organizerIds);
            $cashQuery->whereIn('organizer_id', $organizerIds);
            $workersQuery->whereIn('organizer_id', $organizerIds);
        }

        $events = $eventsQuery->orderByDesc('created_at')->get();
        $orders = $ordersQuery->orderByDesc('created_at')->get();
        $cashRecords = $cashQuery->orderByDesc('created_at')->get();
        $workers = $workersQuery->with('user')->get();
        $opsRule = $tenantId ? HostOperationalRule::where('organizer_id', $tenantId)->first() : null;

        // Reporting period: the same `days` window the charts use now scopes every
        // analytics figure (financials, order/payment breakdowns, event performance).
        // days=0 means all time. Operational queues (payments to review, refunds,
        // cancellations, food prep, unpaid orders) intentionally stay unfiltered —
        // a stale pending payment still needs a decision regardless of the window.
        $analyticsDays = (int) $request->query('days', 0);
        $analyticsDays = in_array($analyticsDays, [0, 7, 30, 90, 365], true) ? $analyticsDays : 0;
        $analyticsSince = $analyticsDays > 0 ? now()->subDays($analyticsDays)->startOfDay() : null;
        $inPeriod = fn ($record, string $field) => $analyticsSince === null
            || ($record->{$field} !== null && Carbon::parse($record->{$field})->gte($analyticsSince));
        $ordersA = $analyticsSince === null ? $orders : $orders->filter(fn ($o) => $inPeriod($o, 'created_at'))->values();
        $cashA = $analyticsSince === null ? $cashRecords : $cashRecords->filter(fn ($c) => $inPeriod($c, 'created_at'))->values();
        $paidOrders = $ordersA->where('status', 'paid');
        $bufferPercent = $opsRule->food_prep_buffer_percent ?? 10;
        $eventTitles = [];
        foreach ($events as $event) {
            $eventTitles[$event->id] = $event->title;
        }
        $settledOrderEvents = [];
        foreach ($orders as $order) {
            if (in_array($order->status, ['paid', 'partially_refunded'], true)) {
                $settledOrderEvents[$order->id] = $order->event_id;
            }
        }
        $prep = [];
        if ($settledOrderEvents !== []) {
            $foodLines = OrderItem::whereIn('order_id', array_keys($settledOrderEvents))->get();
            foreach ($foodLines as $line) {
                // Kitchen prep counts what is cooked: package components, not the package lines that group them.
                if ($line->ticket_tier_id !== null || $line->category === 'Tickets' || $line->line_type === OrderItem::PACKAGE) {
                    continue;
                }
                $eventId = $settledOrderEvents[$line->order_id] ?? '';
                $key = $eventId.'|'.$line->name;
                $prep[$key] ??= ['event' => $eventTitles[$eventId] ?? 'Event', 'item' => $line->name, 'category' => $line->category, 'sold' => 0, 'collected' => 0];
                $prep[$key]['sold'] += (int) $line->quantity;
                $prep[$key]['collected'] += (int) $line->collected_quantity;
            }
        }
        ksort($prep);
        $totalSoldPortions = 0;
        $remainingPortions = 0;
        foreach ($prep as $key => $row) {
            $remaining = max(0, $row['sold'] - $row['collected']);
            $prep[$key]['remaining'] = $remaining;
            $prep[$key]['prep_target'] = (int) ceil(($remaining * (100 + $bufferPercent)) / 100);
            $totalSoldPortions += $row['sold'];
            $remainingPortions += $remaining;
        }
        $prepItems = array_values($prep);

        // Manual payments waiting for the host's decision, oldest first.
        $reviewOrders = [];
        foreach ($orders as $order) {
            if (in_array($order->status, ['payment_submitted', 'under_verification'], true)) {
                $reviewOrders[] = $order;
            }
        }
        usort($reviewOrders, fn ($a, $b) => strcmp((string) $a->created_at, (string) $b->created_at));
        $prepWithBuffer = $opsRule
            ? $opsRule->calculatePrepForecast($remainingPortions)
            : (int) ceil(($remainingPortions * (100 + $bufferPercent)) / 100);

        // Money per currency from the integer *_minor columns; currencies are never added together.
        $financials = RevenueSummary::byCurrency($ordersA, $cashA);

        // Event performance & ticket sales chart data (strictly from real orders and order items)
        $allOrderIds = $ordersA->pluck('id')->all();
        $allOrderItems = $allOrderIds !== []
            ? OrderItem::whereIn('order_id', $allOrderIds)->get()->groupBy('order_id')
            : collect();

        $eventPerformance = [];
        $ticketSalesByTier = [];
        $totalTicketsSold = 0;

        foreach ($events as $ev) {
            $evOrders = $ordersA->where('event_id', $ev->id);
            $evSettledOrders = $evOrders->whereIn('status', ['paid', 'partially_refunded']);
            $evTicketsSold = 0;
            $evFoodPortions = 0;

            foreach ($evSettledOrders as $sOrder) {
                foreach (($allOrderItems->get($sOrder->id) ?? []) as $line) {
                    if ($line->ticket_tier_id !== null || $line->category === 'Tickets') {
                        $evTicketsSold += (int) $line->quantity;
                        $tierKey = $ev->id.'|'.($line->ticket_tier_id ?: $line->name);
                        $ticketSalesByTier[$tierKey] ??= [
                            'event_title' => $ev->title,
                            'tier_name' => $line->name,
                            'sold' => 0,
                        ];
                        $ticketSalesByTier[$tierKey]['sold'] += (int) $line->quantity;
                    } elseif ($line->line_type !== OrderItem::PACKAGE) {
                        $evFoodPortions += (int) $line->quantity;
                    }
                }
            }

            $totalTicketsSold += $evTicketsSold;
            $evCurrency = $ev->currency ?: 'USD';
            $evConfirmedMinor = (int) $evSettledOrders->where('currency', $evCurrency)->sum('total_minor')
                + (int) $evOrders->where('currency', $evCurrency)->where('status', 'partially_paid')->sum('amount_paid_minor');

            $eventPerformance[$ev->id] = [
                'orders_count' => $evOrders->count(),
                'paid_orders_count' => $evSettledOrders->count(),
                'tickets_sold' => $evTicketsSold,
                'food_portions' => $evFoodPortions,
                'confirmed_revenue_formatted' => Money::formatMinor($evConfirmedMinor, $evCurrency),
            ];
        }

        // Order analytics: status breakdown & payment method distribution
        $totalOrdersCount = max(1, $ordersA->count());
        $orderStatusBreakdown = [
            ['label' => 'Verified / Paid', 'count' => $ordersA->whereIn('status', ['paid', 'partially_refunded'])->count(), 'tone' => 'emerald'],
            ['label' => 'Awaiting verification', 'count' => $ordersA->whereIn('status', ['payment_submitted', 'under_verification'])->count(), 'tone' => 'amber'],
            ['label' => 'Pending payment / Partial', 'count' => $ordersA->whereIn('status', ['pending', 'awaiting_payment', 'partially_paid'])->count(), 'tone' => 'sky'],
            ['label' => 'Refunded / Cancelled / Rejected', 'count' => $ordersA->whereIn('status', ['refunded', 'cancelled', 'rejected', 'expired'])->count(), 'tone' => 'neutral'],
        ];
        foreach ($orderStatusBreakdown as &$sRow) {
            $sRow['percent'] = $ordersA->isEmpty() ? 0 : (int) round(($sRow['count'] / $totalOrdersCount) * 100);
        }
        unset($sRow);

        $paymentMethodBreakdown = $ordersA
            ->groupBy(fn ($o) => (string) ($o->method ?: 'other'))
            ->map(fn ($group, $method) => [
                'method' => $method,
                'label' => PaymentStatusPresenter::methodLabel($method),
                'count' => $group->count(),
                'percent' => $ordersA->isEmpty() ? 0 : (int) round(($group->count() / $totalOrdersCount) * 100),
            ])
            ->values()
            ->all();

        // USD financial metrics for U.S. operations
        $usd = $ordersA->where('currency', 'USD');
        $usdPaid = $paidOrders->where('currency', 'USD');
        $usdMajor = fn (int $minor) => Money::ofMinor($minor, 'USD')->toMajorNumber();

        // Gross sales (total orders regardless of status)
        $grossVolumeUSD = $usdMajor((int) $usd->sum('total_minor'));

        // Verified/paid orders (status = paid or confirmed)
        $verifiedPaymentsUSD = $usdMajor((int) $usdPaid->sum('total_minor'));

        // Confirmed payments including partially paid
        $confirmedPaymentsUSD = $usdMajor(
            (int) $usdPaid->sum('total_minor') +
            (int) $usd->where('status', 'partially_paid')->sum('amount_paid_minor')
        );

        // Pending payments (awaiting payment, payment_submitted, under_verification)
        // Do NOT count pending manual-transfer orders as paid revenue
        $pendingPaymentsUSD = $usdMajor(
            (int) $usd->whereIn('status', ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment'])->sum('total_minor') +
            (int) $usd->where('status', 'partially_paid')->sum(fn ($o) => max(0, (int) $o->total_minor - (int) $o->amount_paid_minor))
        );

        // Forecast revenue (confirmed + pending)
        $forecastRevenueUSD = $confirmedPaymentsUSD + $pendingPaymentsUSD;

        // Refunds
        $refundsTotalUSD = $usdMajor((int) $usd->where('status', 'refunded')->sum('total_minor'));

        // Cash received
        $cashReceivedUSD = $usdMajor((int) $cashA->where('currency', 'USD')->sum('amount_minor'));

        // Settled funds (confirmed - refunds)
        $settledFundsUSD = max(0, $confirmedPaymentsUSD - $refundsTotalUSD);

        // Fees and taxes (from order_charges)
        $usdOrderIds = $usd->pluck('id');
        $feesUSD = $usdMajor((int) OrderCharge::whereIn('order_id', $usdOrderIds)
            ->where('currency', 'USD')
            ->where('type', 'fee')
            ->sum('amount_minor'));

        $taxesUSD = $usdMajor((int) OrderCharge::whereIn('order_id', $usdOrderIds)
            ->where('currency', 'USD')
            ->where('type', 'tax')
            ->sum('amount_minor'));

        // Net amount (gross - fees - taxes - refunds)
        $netUSD = max(0, $grossVolumeUSD - $feesUSD - $taxesUSD - $refundsTotalUSD);

        // Pending manual-transfer count
        $pendingTransfersCount = $orders->whereIn('status', ['payment_submitted', 'under_verification'])->count();

        // Legacy JMD support
        $jmd = $ordersA->where('currency', 'JMD');
        $jmdPaid = $paidOrders->where('currency', 'JMD');
        $jmdMajor = fn (int $minor) => Money::ofMinor($minor, 'JMD')->toMajorNumber();
        $grossVolumeJMD = $jmdMajor((int) $jmd->sum('total_minor'));
        $verifiedPaymentsJMD = $jmdMajor((int) $jmdPaid->sum('total_minor'));
        $confirmedPaymentsJMD = $jmdMajor((int) $jmdPaid->sum('total_minor') + (int) $jmd->where('status', 'partially_paid')->sum('amount_paid_minor'));
        $pendingPaymentsJMD = $jmdMajor(
            (int) $jmd->whereIn('status', ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment'])->sum('total_minor')
            + (int) $jmd->where('status', 'partially_paid')->sum(fn ($o) => max(0, (int) $o->total_minor - (int) $o->amount_paid_minor))
        );
        $forecastRevenueJMD = $confirmedPaymentsJMD + $pendingPaymentsJMD;
        $refundsTotalJMD = $jmdMajor((int) $jmd->where('status', 'refunded')->sum('total_minor'));
        $cashReceivedJMD = $jmdMajor((int) $cashA->where('currency', 'JMD')->sum('amount_minor'));
        $settledFundsJMD = max(0, $confirmedPaymentsJMD - $refundsTotalJMD);

        // Settlement & payout transparency: per-currency totals of funds in flight, settled and upcoming.
        $settlementSummary = app(PayoutService::class)->summaryForOrganizers($organizerIds);

        // ── Command-center KPIs, computed from the collections already loaded above ──
        $unpaidOrdersCount = $orders->whereIn('status', ['awaiting_payment', 'pending', 'payment_submitted', 'under_verification', 'partially_paid'])->count();
        $checkedInCount = $analyticsSince === null
            ? (int) $orders->whereNotNull('checked_in_at')->count()
            : (int) $orders->filter(fn ($o) => $o->checked_in_at !== null && Carbon::parse($o->checked_in_at)->gte($analyticsSince))->count();
        $fulfilledPortions = array_sum(array_map(fn ($r) => (int) ($r['collected'] ?? 0), $prep));

        $cancellationRequests = CancellationRequest::with(['order.event'])->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('status', ['pending', 'approved', 'partially_refunded'])->latest('requested_at')->limit(100)->get();
        $refundRequests = RefundRequest::with(['order.event' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('status', [RefundRequest::PENDING, RefundRequest::APPROVED])
            ->latest('created_at')->limit(100)->get();

        // Published events, soonest first — drives "Upcoming events" and the tickets-remaining count.
        $eventStartTs = fn (Event $e) => $e->starts_at?->getTimestamp()
            ?? ($e->event_date_iso ? strtotime((string) $e->event_date_iso) : null);
        $publishedEvents = $events->filter(fn (Event $e) => $e->status === 'published')->values();
        $todayTs = strtotime('today');
        $upcomingList = $publishedEvents
            ->map(fn (Event $e) => ['event' => $e, 'ts' => $eventStartTs($e)])
            ->filter(fn ($row) => $row['ts'] !== null && $row['ts'] >= $todayTs)
            ->sortBy('ts')->take(6)->pluck('event')->values();
        if ($upcomingList->isEmpty()) {
            $upcomingList = $publishedEvents->sortBy($eventStartTs)->take(6)->values();
        }

        // Tickets left on sale: tier capacity minus settled sales. Checkout holds are
        // transient (minutes) and intentionally not subtracted here.
        $ticketsRemaining = 0;
        $ticketsLimited = false;
        foreach ($upcomingList as $ev) {
            $rawTiers = is_array($ev->ticket_tiers) ? $ev->ticket_tiers : [];
            if ($rawTiers === []) {
                continue;
            }
            $soldByTier = TicketPricing::soldByTier($ev);
            foreach ($rawTiers as $tier) {
                if (! is_array($tier) || ($tier['isActive'] ?? true) === false || ($tier['visibility'] ?? 'public') !== 'public') {
                    continue;
                }
                $capacity = TicketTierCatalog::available($tier);
                if ($capacity === null) {
                    continue;
                }
                $ticketsLimited = true;
                $ticketsRemaining += max(0, $capacity - (int) ($soldByTier[(string) ($tier['id'] ?? '')] ?? 0));
            }
        }

        // Recent activity: newest orders and gate check-ins merged into one timeline.
        $toTs = fn ($time) => $time ? (Carbon::parse($time)->getTimestamp()) : 0;
        $activity = collect();
        foreach ($orders->take(40) as $o) {
            $activity->push([
                'ts' => $toTs($o->created_at),
                'at' => $o->created_at,
                'label' => "Order {$o->order_number} · {$o->customer_name}",
                'detail' => PaymentStatusPresenter::label((string) $o->status),
                'event_id' => $o->event_id,
            ]);
        }
        foreach ($orders->filter(fn ($o) => $o->checked_in_at !== null) as $o) {
            $activity->push([
                'ts' => $toTs($o->checked_in_at),
                'at' => $o->checked_in_at,
                'label' => "Checked in · {$o->customer_name}",
                'detail' => "Order {$o->order_number}",
                'event_id' => $o->event_id,
            ]);
        }
        $recentActivity = $activity->sortByDesc('ts')->take(8)->values();

        // Headline revenue: the currency with the most received funds (USD preferred on ties).
        $primaryCurrency = isset($financials['USD']) ? 'USD' : (string) (array_key_first($financials ?? []) ?: 'USD');
        $primaryRevenue = $financials[$primaryCurrency]['received']['formatted'] ?? '—';

        $data = [
            'dashboard' => 'Event Host Command Center',
            'host_name' => $user->name,
            'organizer_id' => $tenantId,
            'role_on_event' => $membership->role->value ?? 'owner',
            'total_events' => $events->count(),
            'total_orders' => $ordersA->count(),
            'analytics_days' => $analyticsDays,
            'paid_orders_count' => $paidOrders->count(),
            'pending_verification_count' => $pendingTransfersCount,
            'financials' => $financials,
            // USD Financial Metrics
            'gross_volume_usd' => $grossVolumeUSD,
            'verified_payments_usd' => $verifiedPaymentsUSD,
            'confirmed_payments_usd' => $confirmedPaymentsUSD,
            'pending_payments_usd' => $pendingPaymentsUSD,
            'forecast_revenue_usd' => $forecastRevenueUSD,
            'refunds_total_usd' => $refundsTotalUSD,
            'cash_received_usd' => $cashReceivedUSD,
            'settled_funds_usd' => $settledFundsUSD,
            'fees_usd' => $feesUSD,
            'taxes_usd' => $taxesUSD,
            'net_usd' => $netUSD,
            // Legacy JMD Financial Metrics
            'cash_receipts_total' => $cashReceivedJMD,
            'gross_volume_jmd' => $grossVolumeJMD,
            'verified_payments_jmd' => $verifiedPaymentsJMD,
            'confirmed_payments_jmd' => $confirmedPaymentsJMD,
            'pending_payments_jmd' => $pendingPaymentsJMD,
            'forecast_revenue_jmd' => $forecastRevenueJMD,
            'refunds_total_jmd' => $refundsTotalJMD,
            'settled_funds_jmd' => $settledFundsJMD,
            // Food and Staff
            'sold_portions' => $totalSoldPortions,
            'prep_with_buffer' => $prepWithBuffer,
            'buffer_percent' => $bufferPercent,
            'prep_items' => $prepItems,
            'active_workers_count' => $workers->where('is_active', true)->count(),
            'events' => $events,
            'recent_orders' => $orders->take(10),
            'review_orders' => $reviewOrders,
            'cancellation_requests' => $cancellationRequests,
            // Customer-initiated refund requests awaiting (or recently past) organizer review.
            'refund_requests' => $refundRequests,
            'workers' => $workers,
            'total_tickets_sold' => $totalTicketsSold,
            'event_performance' => $eventPerformance,
            'ticket_sales_by_tier' => array_values($ticketSalesByTier),
            'order_status_breakdown' => $orderStatusBreakdown,
            'payment_method_breakdown' => $paymentMethodBreakdown,
            'settlement_summary' => $settlementSummary,
            'settlements_pending_count' => collect($settlementSummary)->sum('pending_minor') > 0
                ? collect($settlementSummary)->where('pending_minor', '>', 0)->count() : 0,
            // Command-center KPIs
            'unpaid_orders_count' => $unpaidOrdersCount,
            'checked_in_count' => $checkedInCount,
            'fulfilled_portions' => $fulfilledPortions,
            'tickets_remaining' => $ticketsLimited ? $ticketsRemaining : null,
            'upcoming_events' => $upcomingList->map(fn (Event $e) => ['event' => $e, 'ts' => $eventStartTs($e)])->values(),
            'recent_activity' => $recentActivity,
            'pending_refund_count' => $refundRequests->where('status', RefundRequest::PENDING)->count(),
            'pending_cancellation_count' => $cancellationRequests->where('status', 'pending')->count(),
            'primary_currency' => $primaryCurrency,
            'primary_revenue' => $primaryRevenue,
            'event_titles' => $eventTitles,
        ];

        // Compliance and verification summary for the host's own account (the full page is host.compliance).
        $data['compliance'] = $user->hasRole(AccountType::EVENT_HOST)
            ? app(HostComplianceOverview::class)->for($user)
            : null;

        if ($request->wantsJson()) {
            return response()->json(array_diff_key($data, ['compliance' => 1]) + ['compliance' => $data['compliance'] ? [
                'account' => $data['compliance']['account'],
                'identity_status' => $data['compliance']['identity']['state'],
                'events_needing_information' => count($data['compliance']['events_needing_information']),
                'outstanding_acknowledgements' => count($data['compliance']['acknowledgements']),
                'upcoming_expirations' => count($data['compliance']['expiring']),
            ] : null]);
        }

        return view('dashboards.host', $data);
    }

    /**
     * Live Event Command Center page (Phase 2). The page polls the JSON endpoints under
     * /api/v1/host/live/*; when a broadcast driver is configured the live.* events push updates.
     */
    public function liveDashboard(Request $request): JsonResponse|View|RedirectResponse
    {
        $guard = $this->guardHostAccess($request);
        if ($guard !== null) {
            return $guard;
        }

        return view('host.live-dashboard', [
            'dashboard' => 'Live Event Command Center',
            'host_name' => $request->user()->name,
        ]);
    }

    /**
     * Staff performance page (Phase 2): leaderboard, scan metrics and coverage.
     */
    public function staffPerformance(Request $request): JsonResponse|View|RedirectResponse
    {
        $guard = $this->guardHostAccess($request);
        if ($guard !== null) {
            return $guard;
        }

        return view('host.staff-performance', [
            'dashboard' => 'Staff Performance',
            'host_name' => $request->user()->name,
        ]);
    }

    /**
     * Attendee data export page (GDPR data portability): pick filters and format,
     * then download via the JSON API endpoint. Shows recent export audit history.
     */
    public function attendeeExport(Request $request, string $event): View|RedirectResponse
    {
        $guard = $this->guardHostAccess($request);
        if ($guard !== null) {
            return $guard;
        }

        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);

        return view('host.attendee-export', [
            'event' => $eventModel,
            'ticketTypes' => app(AttendeeDataExportService::class)->ticketTypesFor($eventModel),
            'exportHistory' => DataExportLog::where('event_id', $eventModel->id)->latest()->limit(20)->get(),
            'dashboard' => 'Attendee Data Export',
            'host_name' => $request->user()->name,
        ]);
    }

    /**
     * Shared authorization for host command-center pages: approved host/admin role plus
     * membership on the active tenant (when one is set). Returns a response to short-circuit, or null.
     */
    private function guardHostAccess(Request $request): JsonResponse|RedirectResponse|null
    {
        $user = $request->user();

        if (! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'You must be an approved Event Host to access the Host Command Center.',
                ], 403);
            }

            return redirect()->route('attendee.dashboard')->with('error', 'You must apply and be approved as an Event Host to access the Host Dashboard.');
        }

        $tenantId = TenantContext::id();
        if ($tenantId && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $membership = OrganizerUser::where('organizer_id', $tenantId)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->exists();
            if (! $membership) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'error' => 'Forbidden',
                        'message' => 'You are not authorized to access this event organizer workspace.',
                    ], 403);
                }
                abort(403, 'You are not authorized to access this event organizer workspace.');
            }
        }

        return null;
    }

    /**
     * Record in-person cash receipt.
     */
    public function reviewCancellationRequest(Request $request, string $cancellationId): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected'], 'reason' => ['required', 'string', 'max:500']]);
        try {
            app(CancellationService::class)->review($request->user(), CancellationRequest::findOrFail($cancellationId), $data['decision'], $data['reason']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['cancellation' => $e->getMessage()]);
        }

        return back()->with('success', 'Cancellation request reviewed.');
    }

    public function recordCancellationRefund(Request $request, string $cancellationId): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'], 'reason' => ['required', 'string', 'max:500'],
            'refund_reference' => ['required', 'string', 'max:128'],
        ]);
        $cancellation = CancellationRequest::findOrFail($cancellationId);
        abort_unless(in_array($cancellation->status, ['approved', 'partially_refunded'], true), 422);
        try {
            app(CashLedgerService::class)->refundOrder($request->user(), $cancellation->order_id,
                (string) $data['amount'], $data['reason'], $data['refund_reference']);
        } catch (\InvalidArgumentException|SecurityException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }

        return back()->with('success', 'Completed manual refund recorded.');
    }

    /**
     * Settlement & payout transparency page: pending/processing settlements, itemised fees,
     * expected payout dates and payout history — scoped to the host's own organizers.
     */
    public function settlements(Request $request): JsonResponse|View|RedirectResponse
    {
        $guard = $this->guardHostAccess($request);
        if ($guard !== null) {
            return $guard;
        }

        $user = $request->user();
        $tenantId = TenantContext::id();

        // Same scoping rule as index(): the active tenant, else every organizer the user belongs to;
        // a system administrator with no tenant sees everything.
        if ($tenantId) {
            $organizerIds = [$tenantId];
        } elseif ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $organizerIds = null; // null = all organizers (system admin only)
        } else {
            $organizerIds = OrganizerUser::where('user_id', $user->id)
                ->where('is_active', true)
                ->pluck('organizer_id')
                ->map('strval')
                ->all();
        }

        $settlementQuery = Settlement::withoutGlobalScopes()
            ->with(['feeBreakdowns', 'order:id,order_number', 'event:id,title', 'payout:id,status,scheduled_for,currency,net_minor'])
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->latest('created_at')->limit(100);

        $payoutQuery = Payout::withoutGlobalScopes()
            ->withCount('settlements')
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->latest('scheduled_for')->limit(50);

        $data = [
            'dashboard' => 'Settlements & Payouts',
            'host_name' => $user->name,
            'summary' => app(PayoutService::class)->summaryForOrganizers($organizerIds),
            'payout_schedule' => [
                'frequency' => PayoutService::schedule(),
                'method' => PayoutService::method(),
                'payout_delay_days' => SettlementService::payoutDelayDays(),
                'next_run' => PayoutService::nextRunDate()->toDateString(),
            ],
            'settlements' => $settlementQuery->get(),
            'payouts' => $payoutQuery->get(),
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return view('host.settlements', $data);
    }

    /**
     * Analytics chart data for the host dashboard: daily sales + revenue series, tier and
     * status breakdowns, a simple linear sales forecast, and optional CSV export.
     * Scoped to the same organizer set as the dashboard index.
     */
    public function chartData(Request $request): JsonResponse|StreamedResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);
        abort_unless($user->hasRole(AccountType::EVENT_HOST) || $user->hasRole(AccountType::SYSTEM_ADMIN), 403);

        $tenantId = TenantContext::id();
        if ($tenantId) {
            $membership = OrganizerUser::where('organizer_id', $tenantId)->where('user_id', $user->id)->where('is_active', true)->first();
            abort_unless($membership || $user->hasRole(AccountType::SYSTEM_ADMIN), 403);
            $organizerIds = [$tenantId];
        } elseif ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $organizerIds = null;
        } else {
            $organizerIds = OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id')->all();
        }

        // days=0 means "all time" for the dashboard KPIs; the daily series is still
        // bounded to the maximum window so the payload stays small.
        $days = (int) $request->query('days', 30);
        $days = $days === 0 ? 365 : min(365, max(7, $days));
        $since = now()->subDays($days)->startOfDay();

        $ordersQuery = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('created_at', '>=', $since);
        if ($organizerIds !== null) {
            $ordersQuery->whereIn('organizer_id', $organizerIds);
        }
        if ($request->filled('event')) {
            $ordersQuery->where('event_id', (string) $request->query('event'));
        }
        $orders = $ordersQuery->get(['id', 'status', 'currency', 'total_minor', 'amount_paid_minor', 'created_at', 'event_id']);

        $paidStatuses = ['paid', 'partially_refunded'];
        $paid = $orders->whereIn('status', $paidStatuses);

        // Daily buckets: orders placed and settled revenue per day.
        $defaultCurrency = $paid->first()?->currency ?? $orders->first()?->currency ?? 'USD';
        $byDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            $byDay[$day] = ['date' => $day, 'orders' => 0, 'tickets' => 0, 'revenue_minor' => 0, 'currency' => $defaultCurrency];
        }
        foreach ($orders as $order) {
            $key = $order->created_at?->toDateString();
            if ($key === null || ! isset($byDay[$key])) {
                continue;
            }
            $byDay[$key]['orders']++;
            if (in_array($order->status, $paidStatuses, true)) {
                $byDay[$key]['revenue_minor'] += (int) $order->total_minor;
                $byDay[$key]['currency'] = $order->currency;
            }
        }
        $series = collect(array_values($byDay));

        // Simple linear forecast on daily settled revenue (least squares over the window).
        $forecast = $this->linearForecast($series->pluck('revenue_minor')->map(fn ($v) => (int) $v)->all(), 7);

        $payload = [
            'days' => $days,
            'series' => $series->all(),
            'forecast' => $forecast,
            'status_breakdown' => $orders->groupBy('status')->map->count()->all(),
            'currency' => $series->last()['currency'] ?? 'USD',
        ];

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($series) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['date', 'orders', 'revenue_minor']);
                foreach ($series as $row) {
                    fputcsv($out, [$row['date'], $row['orders'], $row['revenue_minor']]);
                }
                fclose($out);
            }, 'sales-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv']);
        }

        return response()->json($payload);
    }

    /** Least-squares linear trend; returns next N daily predictions (rounded, non-negative). */
    private function linearForecast(array $values, int $ahead): array
    {
        $n = count($values);
        if ($n < 3) {
            return array_fill(0, $ahead, 0);
        }
        $sumX = $sumY = $sumXY = $sumXX = 0.0;
        foreach ($values as $x => $y) {
            $sumX += $x;
            $sumY += $y;
            $sumXY += $x * $y;
            $sumXX += $x * $x;
        }
        $denominator = ($n * $sumXX) - ($sumX * $sumX);
        if (abs($denominator) < 1e-9) {
            return array_fill(0, $ahead, (int) round($sumY / $n));
        }
        $slope = (($n * $sumXY) - ($sumX * $sumY)) / $denominator;
        $intercept = ($sumY - $slope * $sumX) / $n;

        return array_map(
            fn (int $k) => max(0, (int) round($intercept + $slope * ($n + $k))),
            range(0, $ahead - 1)
        );
    }

    /**
     * Host Reward Campaigns page: create/manage point campaigns and host rewards.
     */
    public function rewardCampaigns(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            return redirect()->route('attendee.dashboard')->with('error', 'You must be an approved Event Host to manage reward campaigns.');
        }

        $service = app(RewardService::class);

        return view('host.reward-campaigns', [
            'campaigns' => $service->campaignsForHost($user),
            'rewards' => Reward::where('host_id', $user->id)->orderByDesc('created_at')->get(),
            'analytics' => collect($service->campaignsForHost($user)->map(fn ($c) => $service->campaignAnalytics($c))),
            'user' => $user,
        ]);
    }
}
