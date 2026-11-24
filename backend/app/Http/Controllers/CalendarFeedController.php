<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Support\Ics;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Subscribable calendar feeds (RFC 5545). Two feeds:
 *  - /calendar/organizers/{organizer}.ics — every published public event the organizer has, so fans can subscribe once.
 *  - /calendar/my-events.ics — the signed-in customer's upcoming ticketed events.
 * Both are read-only PUBLISH calendars; private/draft events never appear.
 */
class CalendarFeedController extends Controller
{
    /** Public feed of one organizer's published, public, upcoming events. */
    public function organizer(Request $request, string $organizer): Response
    {
        $org = Organizer::findOrFail($organizer);

        $events = Event::allTenants()
            ->where('organizer_id', $org->id)
            ->where('status', 'published')->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subDay()))
            ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->limit(200)->get();

        $body = Ics::calendar($events->all(), $org->name.' — EventBite events');

        return $this->feed($body, Str::slug($org->name.'-events').'.ics', 'public, max-age=900');
    }

    /** The customer's own feed: upcoming events they hold a settled order for. */
    public function mine(Request $request): Response
    {
        $user = $request->user();

        $events = Event::allTenants()
            ->whereIn('id', Order::allTenants()->where('user_id', $user->id)
                ->whereIn('status', ['paid', 'partially_paid', 'confirmed', 'completed'])
                ->select('event_id'))
            ->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subDay()))
            ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->limit(200)->get();

        $body = Ics::calendar($events->all(), 'My EventBite events');

        return $this->feed($body, 'my-eventbite-events.ics', 'private, no-store');
    }

    private function feed(string $body, string $filename, string $cache): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => $cache,
        ]);
    }
}
