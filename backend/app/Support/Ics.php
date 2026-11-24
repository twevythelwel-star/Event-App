<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Event;
use Illuminate\Support\Carbon;

/**
 * Minimal RFC 5545 iCalendar writer shared by the ticket, widget and public event calendar endpoints.
 * Produces a single VEVENT with the same date/location/detail logic everywhere.
 */
class Ics
{
    /**
     * Build a VCALENDAR body for one event.
     *
     * @param  string  $uid  stable unique id for the VEVENT (order id, event id, …)
     * @param  string  $description  extra lines appended to the event description
     * @param  string  $url  URL attendees should open (ticket page, event page, …)
     */
    public static function event(Event $event, string $uid, string $description = '', string $url = ''): string
    {
        return self::calendar([$event], 'Event', [[$event, $uid, $description, $url]]);
    }

    /**
     * A subscribable VCALENDAR with one VEVENT per entry.
     *
     * @param  array<int, Event>  $events
     * @param  array<int, array{0: Event, 1: string, 2: string, 3: string}>  $entries  [event, uid, description, url]
     */
    public static function calendar(array $events, string $name = 'Events', array $entries = []): string
    {
        if ($entries === []) {
            $entries = array_map(fn (Event $e) => [$e, 'event-'.$e->id, '', route('events.show', $e->id)], $events);
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//EventBite//Events//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::escape($name),
        ];

        foreach ($entries as [$event, $uid, $description, $url]) {
            $lines = array_merge($lines, self::eventLines($event, $uid, $description, $url));
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    /** The VEVENT block (BEGIN:VEVENT … END:VEVENT) for one event. */
    private static function eventLines(Event $event, string $uid, string $description, string $url): array
    {
        $tz = $event->timezone ?: 'America/New_York';
        $starts = $event->starts_at?->copy();
        $ends = $event->ends_at?->copy();
        if ($starts) {
            $ends ??= $starts->copy()->addHours(3);
            $when = [
                'DTSTART:'.$starts->utc()->format('Ymd\THis\Z'),
                'DTEND:'.$ends->utc()->format('Ymd\THis\Z'),
            ];
        } elseif ($event->event_date_iso) {
            $day = Carbon::parse((string) $event->event_date_iso, $tz);
            $when = [
                'DTSTART;VALUE=DATE:'.$day->format('Ymd'),
                'DTEND;VALUE=DATE:'.$day->copy()->addDay()->format('Ymd'),
            ];
        } else {
            $when = [];
        }

        $place = collect([$event->venue_name, $event->street_address, $event->city, $event->state_code])->filter()->implode(', ');
        $detail = trim((string) $event->summary."\n".(string) $event->description.($description !== '' ? "\n{$description}" : ''));

        $lines = array_merge([
            'BEGIN:VEVENT',
            'UID:'.$uid.'@eventbite',
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
        ], $when, [
            'SUMMARY:'.self::escape((string) ($event->title ?: 'Event')),
            'LOCATION:'.self::escape($place),
        ]);
        if ($detail !== '') {
            $lines[] = 'DESCRIPTION:'.self::escape($detail);
        }
        if ($url !== '') {
            $lines[] = 'URL:'.self::escape($url);
        }
        $lines[] = 'END:VEVENT';

        return $lines;
    }

    /** RFC 5545 text: backslash, semicolon, comma and newlines escaped. */
    public static function escape(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\\;', '\\,', '\\n', '\\n'], $text);
    }

    /** RFC 5545 lines are at most 75 octets; longer ones continue on lines starting with a space. */
    public static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 75) {
            $cut = 75;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--; // never split a multi-byte character
            }
            $out .= substr($line, 0, $cut)."\r\n ";
            $line = substr($line, $cut);
        }

        return $out.$line;
    }
}
