<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Event;
use App\Services\Events\EventSchedule;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Where an event is in its life, read from its stored status, its completion stamp and the clock (decision 0012).
 *
 * Draft, unpublished and cancelled are stored statuses. Completed is stored as `completed_at`, stamped by the
 * scheduler once the resolved end has passed or by a host or administrator; the status stays "published" so the
 * past event's page, reviews and surveys keep working. Upcoming and live are never stored: they follow from the
 * clock against the event's resolved start and end, so they are never stale between scheduler runs.
 *
 * An event that has started but has no end time stays live until someone marks it completed: the start alone never
 * completes an event.
 */
enum EventLifecycle: string
{
    case DRAFT = 'draft';
    case UPCOMING = 'upcoming';
    case LIVE = 'live';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
    case UNPUBLISHED = 'unpublished';

    private const DEFAULT_TIMEZONE = 'America/New_York';

    public static function of(Event $event, ?CarbonInterface $now = null): self
    {
        $now ??= now();

        if ($event->status === 'cancelled') {
            return self::CANCELLED;
        }
        if ($event->status !== 'published' && $event->status !== 'unpublished') {
            return self::DRAFT;
        }
        if ($event->completed_at !== null) {
            return self::COMPLETED;
        }
        if ($event->status === 'unpublished') {
            return self::UNPUBLISHED;
        }

        $endsAt = self::endsAt($event);
        if ($endsAt !== null && $endsAt->lessThanOrEqualTo($now)) {
            return self::COMPLETED;
        }
        $startsAt = self::startsAt($event);

        return $startsAt !== null && $startsAt->lessThanOrEqualTo($now) ? self::LIVE : self::UPCOMING;
    }

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::UPCOMING => 'Upcoming',
            self::LIVE => 'Live now',
            self::COMPLETED => 'Completed',
            self::CANCELLED => 'Cancelled',
            self::UNPUBLISHED => 'Unpublished',
        };
    }

    /**
     * Whether the event is over, the one rule every listing, search and profile uses for "past" (decision 0013).
     *
     * Completed events are past. Otherwise an event with a stored end is past once that end has passed (so an event
     * running past midnight is not past at midnight), and one without an end is past from the day after its last day
     * (end_date_iso when it was loaded, else event_date_iso) in its own time zone. It reads stored columns only
     * (completed_at, ends_at, end_date_iso, event_date_iso, timezone), never EventSchedule, so listings that load a
     * narrow column set can ask it.
     */
    public static function hasEnded(Event $event, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        if ($event->completed_at !== null) {
            return true;
        }
        if ($event->ends_at !== null) {
            return $event->ends_at->lessThanOrEqualTo($now);
        }
        // A multi-day event without a stored end runs until its last day; end_date_iso is optional in narrow selects.
        $lastDay = array_key_exists('end_date_iso', $event->getAttributes()) ? $event->end_date_iso : null;
        $date = substr((string) ($lastDay ?: ($event->event_date_iso ?? '')), 0, 10);
        if ($date === '') {
            return false;
        }

        return $date < $now->copy()->setTimezone((string) ($event->timezone ?: self::DEFAULT_TIMEZONE))->toDateString();
    }

    /** The event's end instant (UTC): the stored ends_at, or EventSchedule's reading of its dates and times. */
    public static function endsAt(Event $event): ?CarbonInterface
    {
        return $event->ends_at ?? self::resolved($event)['ends_at'];
    }

    /** The event's start instant (UTC): the stored starts_at, or EventSchedule's reading of its dates and times. */
    public static function startsAt(Event $event): ?CarbonInterface
    {
        return $event->starts_at ?? self::resolved($event)['starts_at'];
    }

    /**
     * Start and end from the event's local dates and times, for rows saved before starts_at / ends_at were stored.
     * A timetable EventSchedule rejects resolves to nothing, so it is never completed automatically.
     *
     * @return array{starts_at: ?CarbonInterface, ends_at: ?CarbonInterface}
     */
    private static function resolved(Event $event): array
    {
        $fields = [
            'event_date_iso' => $event->event_date_iso,
            'end_date_iso' => $event->end_date_iso,
            'start_time' => $event->start_time,
            'end_time' => $event->end_time,
        ];
        try {
            $schedule = EventSchedule::resolve($fields, (string) ($event->timezone ?: self::DEFAULT_TIMEZONE));
        } catch (ValidationException) {
            return ['starts_at' => null, 'ends_at' => null];
        }

        return ['starts_at' => $schedule['starts_at'] ?? null, 'ends_at' => $schedule['ends_at'] ?? null];
    }
}
