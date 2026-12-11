<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SaveVenueLayoutRequest;
use App\Models\VenueSeat;
use App\Services\EventManagementService;
use App\Services\Events\SeatingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The host's venue and seating designer. Authorization and every rule live in SeatingService. */
class VenueDesignerController extends Controller
{
    public function __construct(
        private readonly EventManagementService $events,
        private readonly SeatingService $seating,
    ) {}

    public function show(Request $request, string $id): View
    {
        $event = $this->events->findEvent($request->user(), $id);
        $taken = array_flip($this->seating->takenSeatIds($event));
        $seats = VenueSeat::where('event_id', $event->id)->orderBy('label')->get();

        return view('events.venue-designer', [
            'event' => $event,
            'layout' => $this->seating->layout($event),
            'areas' => $this->seating->areas($event),
            'tiers' => collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])->map(fn ($t) => ['id' => (string) ($t['id'] ?? ''), 'name' => (string) ($t['name'] ?? 'Ticket')])->filter(fn ($t) => $t['id'] !== '')->values(),
            'seatCounts' => $seats->groupBy('area_id')->map(fn ($group) => ['total' => $group->count(), 'sold' => $group->filter(fn ($s) => isset($taken[$s->id]))->count(), 'blocked' => $group->where('is_blocked', true)->count()]),
        ]);
    }

    public function save(SaveVenueLayoutRequest $request, string $id): RedirectResponse
    {
        $data = $request->validated();

        try {
            $this->seating->saveLayout($request->user(), $id, array_values($data['areas'] ?? []), $request->boolean('seat_selection_enabled'), $data['notes'] ?? null,
                isset($data['capacity']) ? (int) $data['capacity'] : null);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['venue' => $e->getMessage()]);
        }

        return redirect()->route('events.venue-designer', $id)->with('status', 'Venue plan saved.');
    }
}
