<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\Ics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Public "add to calendar" for an event: an .ics download plus deep links into Google Calendar and
 * Outlook on the web. Only published, non-private events get calendar links — drafts behave as not
 * found, same rule as the public event page.
 */
class CalendarIntegrationController extends Controller
{
    public function ics(Request $request, string $event): Response
    {
        $model = $this->publicEvent($event);
        $body = Ics::event(
            $model,
            'event-'.$model->id,
            'See you there — '.url('/'),
            route('events.show', $model->id),
        );

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.Str::slug((string) $model->title ?: 'event').'.ics"',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function google(Request $request, string $event): RedirectResponse
    {
        $model = $this->publicEvent($event);
        [$start, $end] = $this->window($model);

        $query = http_build_query([
            'action' => 'TEMPLATE',
            'text' => (string) $model->title,
            'dates' => $start.'/'.$end,
            'details' => trim((string) $model->summary.' '.(string) $model->description).' '.route('events.show', $model->id),
            'location' => $this->place($model),
        ]);

        return redirect()->away('https://calendar.google.com/calendar/render?'.$query);
    }

    public function outlook(Request $request, string $event): RedirectResponse
    {
        $model = $this->publicEvent($event);
        [$start, $end] = $this->window($model);

        $query = http_build_query([
            'path' => '/calendar/action/compose',
            'rru' => 'addevent',
            'subject' => (string) $model->title,
            'startdt' => Carbon::parse($start)->utc()->toIso8601String(),
            'enddt' => Carbon::parse($end)->utc()->toIso8601String(),
            'body' => trim((string) $model->summary.' '.(string) $model->description).' '.route('events.show', $model->id),
            'location' => $this->place($model),
        ]);

        return redirect()->away('https://outlook.live.com/calendar/0/deeplink/compose?'.$query);
    }

    /** The event if it is publicly visible; anything else is a 404 like the public page. */
    private function publicEvent(string $id): Event
    {
        $event = Event::findOrFail($id);
        abort_unless($event->isPubliclyViewable(), 404);

        return $event;
    }

    /** "YYYYMMDDTHHMMSSZ" start/end pair in UTC; all-day events use bare dates. */
    private function window(Event $event): array
    {
        if ($event->starts_at) {
            $start = Carbon::parse($event->starts_at)->utc();
            $end = $event->ends_at ? Carbon::parse($event->ends_at)->utc() : $start->copy()->addHours(3);

            return [$start->format('Ymd\THis\Z'), $end->format('Ymd\THis\Z')];
        }

        $day = Carbon::parse((string) $event->event_date_iso, $event->timezone ?: 'America/New_York');

        return [$day->format('Ymd'), $day->copy()->addDay()->format('Ymd')];
    }

    private function place(Event $event): string
    {
        return collect([$event->venue_name, $event->street_address, $event->city, $event->state_code])
            ->filter()->implode(', ');
    }
}
