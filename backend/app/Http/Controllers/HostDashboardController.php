<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Models\CancellationRequest;
use App\Models\DataExportLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payout;
use App\Models\Reward;
use App\Models\Settlement;
use App\Services\AttendeeDataExportService;
use App\Services\CancellationService;
use App\Services\CashLedgerService;
use App\Services\EventManagementService;
use App\Services\Host\HostDashboardScope;
use App\Services\Host\HostDashboardService;
use App\Services\PayoutService;
use App\Services\RewardService;
use App\Services\SettlementService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HostDashboardController extends Controller
{
    /**
     * Event Host Dashboard Overview: Ticketing, Kitchen Operations & Worker Oversight.
     */
    public function index(Request $request, HostDashboardService $dashboard): JsonResponse|View|RedirectResponse
    {
        $user = $request->user();
        // The page asks for the user's roles many times (access, compliance, navigation): read them once.
        $user->loadMissing('userRoles');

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

        // Enforce ownership: in an organizer's context the user must be a member of it or a system admin.
        $scope = HostDashboardScope::for($user);
        if ($scope === null) {
            if ($request->wantsJson()) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'You are not authorized to access this event organizer workspace.',
                ], 403);
            }
            abort(403, 'You are not authorized to access this event organizer workspace.');
        }

        $data = $dashboard->build($user, $scope, HostDashboardService::analyticsPeriod($request->query('days', 0)));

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
    public function rewardCampaigns(Request $request): View|RedirectResponse|JsonResponse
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
