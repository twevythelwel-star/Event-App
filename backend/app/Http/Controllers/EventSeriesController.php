<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\EventSeries;
use App\Services\EventManagementService;
use App\Services\EventSeriesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Host-facing recurring events: define a schedule once, generate one draft per occurrence, and manage
 * the whole run (pause / cancel) from one place. Only organizers the user manages are ever touched —
 * anything else is "not found", matching EventController's convention.
 */
class EventSeriesController extends Controller
{
    public function __construct(
        private readonly EventManagementService $events,
        private readonly EventSeriesService $series,
    ) {}

    /** The series this user may see, scoped to their manageable organizers. */
    private function findSeries(Request $request, string $id): EventSeries
    {
        $organizers = $this->events->manageableOrganizerIds($request->user());
        $query = EventSeries::withoutGlobalScopes()->whereKey($id);
        if ($organizers !== null) {
            $query->whereIn('organizer_id', $organizers);
        }

        return $query->firstOrFail();
    }

    /** All series the user manages, newest first, with occurrence counts. */
    public function index(Request $request): View
    {
        $organizers = $this->events->manageableOrganizerIds($request->user());
        $query = EventSeries::withoutGlobalScopes()->with('templateEvent:id,title,event_date_iso')->latest();
        if ($organizers !== null) {
            $query->whereIn('organizer_id', $organizers);
        }
        $series = $query->get();

        // Events the user can pick as the template a series repeats.
        $templates = $this->events->eventsQuery($request->user())
            ->whereNotNull('event_date_iso')
            ->orderByDesc('event_date_iso')
            ->limit(50)
            ->get(['id', 'title', 'event_date_iso', 'venue_name', 'organizer_id']);

        return view('events.series', [
            'series' => $series,
            'templates' => $templates,
            'frequencies' => EventSeries::FREQUENCIES,
        ]);
    }

    /** Create a series from one of the user's events. */
    public function store(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'template_event_id' => ['required', 'string'],
            'title' => ['nullable', 'string', 'max:255'],
            'frequency' => ['required', 'in:'.implode(',', array_keys(EventSeries::FREQUENCIES))],
            'first_occurrence_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:first_occurrence_date'],
            'occurrences_count' => ['nullable', 'integer', 'min:1', 'max:'.EventSeries::MAX_OCCURRENCES],
        ]);
        $validator->validate();

        // 404s for events the user does not manage — same as every other host event action.
        $template = $this->events->findEvent($request->user(), (string) $request->input('template_event_id'));

        $series = $this->series->create($request->user(), $template, $validator->validated());

        return redirect()->route('event-series.show', $series)
            ->with('success', 'Series created. Generate the occurrences when you are ready.');
    }

    /** Series detail: schedule, generated occurrences and pending dates. */
    public function show(Request $request, string $series): View
    {
        $series = $this->findSeries($request, $series)->load([
            'templateEvent:id,title,event_date_iso,venue_name',
            'events' => fn ($q) => $q->withoutGlobalScopes()->orderBy('event_date_iso'),
        ]);

        return view('events.series-show', [
            'series' => $series,
            'occurrenceDates' => $this->series->occurrenceDates($series),
            'pendingDates' => $this->series->pendingDates($series),
            'frequencies' => EventSeries::FREQUENCIES,
        ]);
    }

    /** Generate draft events for every occurrence that does not have one yet. */
    public function generate(Request $request, string $series): RedirectResponse
    {
        $series = $this->findSeries($request, $series);
        $result = $this->series->generate($series);

        return redirect()->route('event-series.show', $series)->with(
            'success',
            $result['created'] > 0
                ? "Created {$result['created']} draft event(s)".($result['skipped'] > 0 ? "; {$result['skipped']} already existed." : '.')
                : 'Every occurrence already has an event.'
        );
    }

    /** Pause, resume or cancel the series (and its unpublished occurrences). */
    public function updateStatus(Request $request, string $series): RedirectResponse
    {
        $request->validate(['status' => ['required', 'in:'.implode(',', EventSeries::STATUSES)]]);
        $series = $this->findSeries($request, $series);
        $this->series->setStatus($series, (string) $request->input('status'));

        return redirect()->route('event-series.show', $series)->with('success', 'Series '.$series->fresh()->status.'.');
    }
}
