<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\AccountType;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\AlertService;
use App\Services\AnalyticsService;
use App\Services\EventManagementService;
use App\Services\LiveEventService;
use App\Services\OrderOperationsService;
use App\Services\StaffPerformanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Live Event Command Center API. All endpoints are JSON, scoped to events the
 * signed-in user manages (EventManagementService::findEvent enforces ownership),
 * with short-lived server-side caching in LiveEventService. Clients poll these
 * endpoints; when a broadcast driver is configured the AdmissionScanned /
 * FoodOrderStatusChanged / CapacityThresholdReached events push the same updates.
 */
class LiveDashboardController extends Controller
{
    public function __construct(
        protected LiveEventService $live,
        protected StaffPerformanceService $staffPerformance,
        protected AnalyticsService $analytics,
        protected AlertService $alerts,
        protected EventManagementService $events,
        protected OrderOperationsService $operations,
    ) {}

    /**
     * Live stats for every event the user manages (event picker + overview badges).
     */
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorizeHost($user);

        return response()->json([
            'events' => $this->live->overview($user),
            'alerts' => $this->alerts->openAlertsForUser($user),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * All open operational alerts across the user's events.
     */
    public function alerts(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorizeHost($user);

        return response()->json([
            'alerts' => $this->alerts->openAlertsForUser($user),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Full live snapshot for one event: admission counter, food board, sales, capacity.
     */
    public function snapshot(Request $request, string $eventId): JsonResponse
    {
        $event = $this->events->findEvent($request->user(), $eventId);

        return response()->json($this->live->snapshot($event));
    }

    /**
     * Staff performance leaderboard and per-worker metrics for an event.
     */
    public function staff(Request $request, string $eventId): JsonResponse
    {
        $event = $this->events->findEvent($request->user(), $eventId);

        return response()->json($this->staffPerformance->performanceForEvent($event));
    }

    /**
     * Analytics dashboard: sales trends, peak hours, food forecasting, check-in velocity.
     */
    public function analytics(Request $request, string $eventId): JsonResponse
    {
        $event = $this->events->findEvent($request->user(), $eventId);

        return response()->json($this->analytics->eventAnalytics($event));
    }

    /**
     * Export event report: CSV download by default; format=pdf returns a printable
     * HTML report the browser can save as PDF.
     */
    public function export(Request $request, string $eventId): StreamedResponse|Response
    {
        $event = $this->events->findEvent($request->user(), $eventId);
        $format = strtolower((string) $request->query('format', 'csv'));

        if ($format === 'pdf') {
            return $this->pdfReport($event);
        }

        return $this->csvExport($event);
    }

    /**
     * Staff-facing activity logging (gate scans, handovers, station notes). Allowed for
     * anyone with scan/collect capability on the event — not just organizers.
     */
    public function logActivity(Request $request, string $eventId): JsonResponse
    {
        $user = $request->user();

        $event = Event::withoutGlobalScopes()->whereKey($eventId)->firstOrFail();
        $caps = $this->operations->capabilitiesFor($user, (string) $event->organizer_id, (string) $event->id);
        abort_unless($caps['scan'] || $caps['collect'] || $caps['verify'], 403, 'You do not have an active staff assignment for this event.');

        $data = $request->validate([
            'action' => ['required', 'string', 'max:64'],
            'meta' => ['nullable', 'array'],
        ]);

        abort_unless(in_array($data['action'], StaffPerformanceService::LOGGABLE_ACTIONS, true), 422, 'Unsupported activity action.');

        $this->staffPerformance->recordActivity($user, $event, $data['action'], $data['meta'] ?? []);

        return response()->json(['success' => true]);
    }

    private function authorizeHost(User $user): void
    {
        if (! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            abort(403, 'You must be an approved Event Host to access the Live Command Center.');
        }
    }

    private function csvExport(Event $event): StreamedResponse
    {
        $filename = 'eventbite-'.Str::slug($event->title).'-report-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($event) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Event', $event->title]);
            fputcsv($out, ['Event ID', $event->id]);
            fputcsv($out, ['Generated At', now()->toDateTimeString()]);
            fputcsv($out, []);
            fputcsv($out, ['Orders']);
            fputcsv($out, ['Order Number', 'Ticket Code', 'Customer', 'Status', 'Fulfillment', 'Method', 'Total', 'Currency', 'Created At', 'Checked In At']);

            Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
                ->orderBy('created_at')
                ->chunk(500, function ($orders) use ($out) {
                    foreach ($orders as $order) {
                        fputcsv($out, [
                            $order->order_number,
                            $order->ticket_code,
                            $order->customer_name,
                            $order->status,
                            $order->fulfillment_status,
                            $order->method,
                            $order->total_minor / 100,
                            $order->currency,
                            $order->created_at?->toDateTimeString(),
                            $order->checked_in_at?->toDateTimeString(),
                        ]);
                    }
                });

            fputcsv($out, []);
            fputcsv($out, ['Order Items']);
            fputcsv($out, ['Order Number', 'Item', 'Category', 'Qty', 'Collected', 'Unit Minor', 'Line Total Minor', 'Currency', 'Handover Status']);

            OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
                ->orderBy('orders.created_at')
                ->select('orders.order_number', 'order_items.*')
                ->chunk(500, function ($items) use ($out) {
                    foreach ($items as $item) {
                        fputcsv($out, [
                            $item->order_number,
                            $item->name,
                            $item->category,
                            $item->quantity,
                            $item->collected_quantity,
                            $item->unit_price_minor,
                            $item->line_total_minor,
                            $item->currency,
                            $item->handover_status,
                        ]);
                    }
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Printable HTML report — the browser's "Save as PDF" produces the PDF artifact.
     */
    private function pdfReport(Event $event): Response
    {
        $snapshot = $this->live->snapshot($event);
        $analytics = $this->analytics->eventAnalytics($event);

        return response()->view('host.live-report', [
            'event' => $event,
            'snapshot' => $snapshot,
            'analytics' => $analytics,
            'generatedAt' => now(),
        ]);
    }
}
