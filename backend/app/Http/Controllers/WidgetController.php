<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventWidget;
use App\Models\WidgetEvent;
use App\Services\EventManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Embeddable event widgets: a host configures a card/button/banner once, pastes the
 * snippet into any site, and the public /widgets/{event}/embed endpoint renders it.
 * Impressions, clicks and calendar adds are tracked per event for widget analytics.
 */
class WidgetController extends Controller
{
    public const TYPES = ['event_card', 'ticket_button', 'banner'];

    /** The embeddable widget markup (public, rate-limited, cacheable briefly). */
    public function embed(Request $request, Event $event): Response
    {
        abort_unless($event->status === 'published' && $event->visibility !== 'private', 404);

        $widget = EventWidget::where('event_id', $event->id)->where('is_active', true)->latest()->first();
        $config = array_merge([
            'theme' => 'dark',
            'accent' => '#7c3aed',
            'show_price' => true,
            'show_date' => true,
            'show_venue' => true,
            'size' => 'medium',
        ], (array) ($widget->config ?? []));
        // Query-string overrides let a host preview variants without saving.
        foreach (['theme', 'accent', 'size'] as $key) {
            if ($request->filled($key)) {
                $config[$key] = mb_substr((string) $request->query($key), 0, 40);
            }
        }

        $this->record($event, $widget, 'embed_view', $request);

        return response()->view('widgets.event-embed', [
            'event' => $event,
            'widget' => $widget,
            'type' => $widget->type ?? 'event_card',
            'config' => $config,
            'eventUrl' => route('events.show', $event->id),
            'trackUrl' => route('widgets.track', $event->id),
            // Embeddable by design: hosts iframe this on their own sites, so framing is
            // explicitly allowed via CSP frame-ancestors (X-Frame-Options is skipped when
            // a CSP with frame-ancestors is present — see SecurityHeaders).
        ])->header('Cache-Control', 'public, max-age=60')
            ->header('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'unsafe-inline'; img-src 'self' data: https:; frame-ancestors *;");
    }

    /** Interaction beacon from widget.js (impression / click / calendar add). */
    public function track(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:impression,click,calendar_add'],
        ]);
        $widget = EventWidget::where('event_id', $event->id)->where('is_active', true)->latest()->first();
        $this->record($event, $widget, $data['type'], $request);

        return response()->json(['ok' => true]);
    }

    /** Host: widget settings, embed snippet, docs and analytics for one event. */
    public function manage(Request $request, Event $event): View|RedirectResponse
    {
        $event = $this->managedEvent($request, $event);
        $widget = EventWidget::where('event_id', $event->id)->latest()->first();

        return view('host.widget', [
            'event' => $event,
            'widget' => $widget,
            'types' => self::TYPES,
            'embedUrl' => route('widgets.embed', $event->id),
            'snippet' => $this->snippet($event, $widget->type ?? 'event_card'),
            'analytics' => $this->analyticsFor($event->id, 30),
            'calendarUrl' => route('host.events.widget.calendar', $event->id),
        ]);
    }

    public function save(Request $request, Event $event): RedirectResponse
    {
        $event = $this->managedEvent($request, $event);
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'theme' => ['nullable', 'in:dark,light,brand'],
            'accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'size' => ['nullable', 'in:small,medium,large'],
            'show_price' => ['nullable', 'boolean'],
            'show_date' => ['nullable', 'boolean'],
            'show_venue' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $config = [
            'theme' => $data['theme'] ?? 'dark',
            'accent' => $data['accent'] ?? '#7c3aed',
            'size' => $data['size'] ?? 'medium',
            'show_price' => (bool) ($data['show_price'] ?? true),
            'show_date' => (bool) ($data['show_date'] ?? true),
            'show_venue' => (bool) ($data['show_venue'] ?? true),
        ];

        $widget = EventWidget::where('event_id', $event->id)->latest()->first()
            ?? new EventWidget(['event_id' => $event->id]);
        $widget->forceFill([
            'type' => $data['type'],
            'config' => $config,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ])->save();

        return redirect()->route('host.events.widget', $event->id)
            ->with('success', 'Widget saved. Paste the embed snippet on your site to start showing it.');
    }

    /** Widget analytics JSON for one event (last N days, default 30). */
    public function analytics(Request $request, Event $event): JsonResponse
    {
        $event = $this->managedEvent($request, $event);
        $days = min(365, max(1, (int) $request->query('days', 30)));

        return response()->json($this->analyticsFor($event->id, $days));
    }

    /** "Add to calendar" for hosts: a downloadable .ics for the event itself. */
    public function calendar(Request $request, Event $event): StreamedResponse
    {
        $event = $this->managedEvent($request, $event);
        $start = $event->starts_at ?? ($event->event_date_iso ? Carbon::parse((string) $event->event_date_iso) : null);
        abort_if($start === null, 404);
        $tz = $event->timezone ?: config('app.timezone');
        $end = $event->ends_at ?? $start->copy()->addHours(3);
        $location = collect([$event->venue_name, $event->street_address, $event->city, $event->state_code])->filter()->implode(', ');
        $url = route('events.show', $event->id);

        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//EventBite//Widgets//EN', 'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT',
            'UID:'.$event->id.'@eventbite',
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$start->copy()->setTimezone($tz)->format('Ymd\THis'),
            'DTEND:'.$end->copy()->setTimezone($tz)->format('Ymd\THis'),
            'SUMMARY:'.$this->escapeIcs($event->title),
            $location !== '' ? 'LOCATION:'.$this->escapeIcs($location) : null,
            'URL:'.$url,
            'DESCRIPTION:'.$this->escapeIcs('Tickets and details: '.$url),
            'END:VEVENT', 'END:VCALENDAR',
        ]);

        return response()->streamDownload(function () use ($ics) {
            echo $ics;
        }, 'event-'.Str::slug((string) $event->title).'.ics', [
            'Content-Type' => 'text/calendar; charset=utf-8',
        ]);
    }

    // ------------------------------------------------------------------

    private function managedEvent(Request $request, Event $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), (string) $event->id);
    }

    /** The copy-paste snippet a host puts on their site. */
    private function snippet(Event $event, string $type): string
    {
        $url = route('widgets.embed', $event->id);

        return match ($type) {
            'ticket_button' => '<a href="'.$url.'?type=button" target="_blank" rel="noopener">Get tickets</a>',
            'banner' => '<iframe src="'.$url.'?type=banner" width="100%" height="90" style="border:0" loading="lazy" title="EventBite event widget"></iframe>',
            default => '<iframe src="'.$url.'" width="360" height="420" style="border:0;border-radius:12px" loading="lazy" title="EventBite event widget"></iframe>'
                ."\n<script src=\"/js/widget.js\" data-event=\"".$event->id.'" async></script>',
        };
    }

    /** @return array{impressions:int, clicks:int, calendar_adds:int, embed_views:int, by_day:list<array> } */
    private function analyticsFor(string $eventId, int $days): array
    {
        $since = now()->subDays($days);
        $counts = WidgetEvent::where('event_id', $eventId)->where('created_at', '>=', $since)
            ->selectRaw('type, COUNT(*) as count')->groupBy('type')->pluck('count', 'type');

        $byDay = WidgetEvent::where('event_id', $eventId)->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, type, COUNT(*) as count')
            ->groupBy('day', 'type')->orderBy('day')->toBase()->get()
            ->groupBy('day')->map(fn ($rows) => [
                'day' => $rows->first()->day,
                'impressions' => (int) ($rows->firstWhere('type', 'impression')->count ?? 0) + (int) ($rows->firstWhere('type', 'embed_view')->count ?? 0),
                'clicks' => (int) ($rows->firstWhere('type', 'click')->count ?? 0),
                'calendar_adds' => (int) ($rows->firstWhere('type', 'calendar_add')->count ?? 0),
            ])->values();

        return [
            'days' => $days,
            'impressions' => (int) ($counts['impression'] ?? 0) + (int) ($counts['embed_view'] ?? 0),
            'clicks' => (int) ($counts['click'] ?? 0),
            'calendar_adds' => (int) ($counts['calendar_add'] ?? 0),
            'embed_views' => (int) ($counts['embed_view'] ?? 0),
            'by_day' => $byDay->all(),
        ];
    }

    private function record(Event $event, ?EventWidget $widget, string $type, Request $request): void
    {
        try {
            WidgetEvent::create([
                'event_id' => $event->id,
                'widget_id' => $widget?->id,
                'type' => $type,
                'referrer' => mb_substr((string) $request->headers->get('referer', ''), 0, 255) ?: null,
                'visitor_hash' => $request->hasSession()
                    ? substr(hash('sha256', (string) $request->session()->getId()), 0, 32)
                    : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function escapeIcs(string $text): string
    {
        return str_replace(["\r\n", "\n", ',', ';'], ['\n', '\n', '\,', '\;'], $text);
    }
}
