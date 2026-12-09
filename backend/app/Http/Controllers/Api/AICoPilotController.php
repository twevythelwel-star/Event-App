<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AIEventCreationRequest;
use App\Models\Event;
use App\Models\EventActivity;
use App\Services\AI\AICoPilotService;
use App\Services\AI\EventDescriptionGenerator;
use App\Services\AI\OperationalAnalyzer;
use App\Services\AI\ReportGenerator;
use App\Services\AI\SalesForecaster;
use App\Services\AI\ScheduleOptimizer;
use App\Services\EventManagementService;
use App\Services\Events\EventSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * AI Event Co-pilot endpoints for event hosts.
 *
 * Every endpoint is scoped to events the signed-in user manages (same rule as
 * the reports API — unknown or foreign events answer 404). All AI calls are
 * rate-limited via route middleware, cached inside AICoPilotService, and every
 * feature has a deterministic fallback so a provider outage never breaks the
 * host's workflow.
 */
class AICoPilotController extends Controller
{
    public function __construct(
        protected EventManagementService $events,
        protected AICoPilotService $ai,
        protected EventDescriptionGenerator $descriptions,
        protected ScheduleOptimizer $schedules,
        protected SalesForecaster $forecaster,
        protected OperationalAnalyzer $operations,
        protected ReportGenerator $reports,
    ) {}

    /**
     * Co-pilot status for the UI: which provider is active and whether remote AI is usable.
     */
    public function status(): JsonResponse
    {
        return response()->json([
            'enabled' => (bool) config('ai.enabled', true),
            'provider' => $this->ai->provider(),
            'ai_available' => $this->ai->available(),
            'features' => [
                'event_creation_assist' => true,
                'schedule_optimization' => true,
                'sales_forecasting' => true,
                'operational_analytics' => true,
                'post_event_reports' => true,
            ],
        ]);
    }

    /**
     * The host-facing co-pilot page (Blade). Loaded under the normal web auth group.
     */
    public function page(): View
    {
        return view('host.ai-copilot', [
            'ai' => [
                'enabled' => (bool) config('ai.enabled', true),
                'provider' => $this->ai->provider(),
                'available' => $this->ai->available(),
            ],
        ]);
    }

    /**
     * Event creation assistant: description, categories, venue type, pricing, marketing copy.
     */
    public function eventAssist(AIEventCreationRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->descriptions->assist($request->validated())]);
    }

    /**
     * Generate (or re-order) a conflict-free schedule for an event the host manages.
     */
    public function optimizeSchedule(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);

        $data = $request->validate([
            'activities' => ['required', 'array', 'min:1', 'max:60'],
            'activities.*.title' => ['required', 'string', 'min:1', 'max:200'],
            'activities.*.kind' => ['sometimes', 'nullable', 'string', 'max:32'],
            'activities.*.duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:480'],
            'activities.*.performer_names' => ['sometimes', 'nullable', 'array', 'max:10'],
            'activities.*.performer_names.*' => ['string', 'max:120'],
            'activities.*.stage' => ['sometimes', 'nullable', 'string', 'max:120'],
            'constraints' => ['sometimes', 'nullable', 'array'],
            'constraints.date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'constraints.doors_open' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
            'constraints.start_time' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
            'constraints.end_time' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
        ]);

        return response()->json(['data' => $this->schedules->buildSchedule($event, $data['activities'], $data['constraints'] ?? [])]);
    }

    /**
     * Ordering suggestions for the event's saved performers.
     */
    public function performerOrder(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);

        return response()->json(['data' => [
            'event_id' => $event->id,
            'performers' => $this->schedules->suggestPerformerOrder($event),
        ]]);
    }

    /**
     * Conflicts in the event's currently saved schedule.
     */
    public function scheduleConflicts(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);
        $activities = EventActivity::withoutGlobalScopes()->where('event_id', $event->id)->orderBy('starts_at')->get();

        return response()->json(['data' => [
            'event_id' => $event->id,
            'conflicts' => $this->schedules->detectConflicts($activities),
        ]]);
    }

    /**
     * Ticket + food sales forecast with pricing recommendations.
     */
    public function salesForecast(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);

        return response()->json(['data' => $this->forecaster->forecast($event)]);
    }

    /**
     * Operational bottlenecks, staffing and food-prep insights.
     */
    public function operations(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);

        return response()->json(['data' => $this->operations->analyze($event)]);
    }

    /**
     * Automated post-event report with AI insights.
     */
    public function report(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);

        return response()->json(['data' => $this->reports->generate($event)]);
    }

    /**
     * Marketing copy for an existing event.
     */
    public function marketingCopy(Request $request, string $eventId): JsonResponse
    {
        $event = $this->eventFor($request, $eventId);
        $request->validate(['audience' => ['sometimes', 'nullable', 'string', 'max:200']]);

        return response()->json(['data' => $this->descriptions->marketingCopy($event, $request->input('audience'))]);
    }

    private function eventFor(Request $request, string $eventId): Event
    {
        // Same rule as the reports API: only events this user manages; anything else is a 404.
        return $this->events->findEvent($request->user(), $eventId);
    }
}
