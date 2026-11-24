<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\EventSeries;
use App\Models\MenuItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Recurring events: computes the occurrence calendar for a series and generates one draft event per
 * occurrence by cloning the series' template event (details, menu and ticket tiers carry over; the
 * host still reviews and publishes each occurrence through the normal event workflow).
 */
class EventSeriesService
{
    /**
     * The occurrence dates (Y-m-d, in the series timezone's calendar) the series covers, capped at
     * EventSeries::MAX_OCCURRENCES. Stops at whichever comes first: end_date or occurrences_count.
     *
     * @return list<string>
     */
    public function occurrenceDates(EventSeries $series): array
    {
        $tz = new \DateTimeZone($series->timezone ?: config('events.market.default_timezone', 'America/New_York'));
        $cursor = CarbonImmutable::parse($series->first_occurrence_date->toDateString(), $tz)->startOfDay();
        $end = $series->end_date ? CarbonImmutable::parse($series->end_date->toDateString(), $tz)->startOfDay() : null;
        $limit = max(1, min(EventSeries::MAX_OCCURRENCES, (int) $series->occurrences_count));

        $dates = [];
        for ($i = 0; $i < $limit; $i++) {
            if ($end !== null && $cursor->gt($end)) {
                break;
            }
            $dates[] = $cursor->toDateString();
            $cursor = match ($series->frequency) {
                'biweekly' => $cursor->addWeeks(2),
                'monthly' => $cursor->addMonthNoOverflow(),
                default => $cursor->addWeek(),
            };
        }

        return $dates;
    }

    /**
     * Create a series for a template event the user manages. The template's organizer owns the series.
     *
     * @param  array<string, mixed>  $data  frequency, first_occurrence_date, occurrences_count, end_date?, title?
     */
    public function create(User $user, Event $template, array $data): EventSeries
    {
        $frequency = (string) ($data['frequency'] ?? 'weekly');
        if (! isset(EventSeries::FREQUENCIES[$frequency])) {
            throw new \InvalidArgumentException('Choose a valid frequency: weekly, biweekly or monthly.');
        }

        $count = (int) ($data['occurrences_count'] ?? 8);
        $count = max(1, min(EventSeries::MAX_OCCURRENCES, $count));

        return EventSeries::create([
            'organizer_id' => $template->organizer_id,
            'template_event_id' => $template->id,
            'title' => trim((string) ($data['title'] ?? '')) !== '' ? trim((string) $data['title']) : $template->title,
            'frequency' => $frequency,
            'timezone' => $template->timezone ?: config('events.market.default_timezone', 'America/New_York'),
            'first_occurrence_date' => $data['first_occurrence_date'],
            'end_date' => $data['end_date'] ?? null,
            'occurrences_count' => $count,
            'status' => 'active',
        ]);
    }

    /**
     * Generate draft events for every occurrence that does not have one yet. Idempotent: re-running
     * only creates the occurrences still missing, so a host can top up a partially generated series.
     *
     * @return array{created: int, skipped: int, events: Collection<int, Event>}
     */
    public function generate(EventSeries $series): array
    {
        abort_unless($series->isActive(), 422, 'Only an active series can generate events.');
        $template = $series->templateEvent()->withoutGlobalScopes()->first();
        abort_if($template === null, 422, 'The template event for this series no longer exists.');

        $existingDates = Event::withoutGlobalScopes()
            ->where('event_series_id', $series->id)
            ->whereNotNull('event_date_iso')
            ->pluck('event_date_iso')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->flip();

        $created = collect();
        $skipped = 0;
        foreach ($this->occurrenceDates($series) as $date) {
            if ($existingDates->has($date)) {
                $skipped++;

                continue;
            }
            $created->push($this->cloneOccurrence($series, $template, $date));
        }

        return ['created' => $created->count(), 'skipped' => $skipped, 'events' => $created];
    }

    /**
     * Pause or cancel a series. Cancelling also cancels the occurrences that were never published;
     * published occurrences keep running and stay the host's to manage individually.
     */
    public function setStatus(EventSeries $series, string $status): void
    {
        abort_unless(in_array($status, EventSeries::STATUSES, true), 422);
        $series->update(['status' => $status]);

        if ($status === 'cancelled') {
            Event::withoutGlobalScopes()
                ->where('event_series_id', $series->id)
                ->whereIn('status', ['draft', 'unpublished'])
                ->update(['status' => 'cancelled']);
        }
    }

    /** The occurrences that have not been turned into events yet (for the "next up" preview). */
    public function pendingDates(EventSeries $series): array
    {
        $existing = Event::withoutGlobalScopes()
            ->where('event_series_id', $series->id)
            ->whereNotNull('event_date_iso')
            ->pluck('event_date_iso')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->flip();

        return array_values(array_filter(
            $this->occurrenceDates($series),
            fn (string $date) => ! $existing->has($date)
        ));
    }

    /**
     * Clone the template for one occurrence date. The clone is always a draft — publishing still goes
     * through the normal readiness checks — with the schedule fields rewritten for the new date.
     */
    private function cloneOccurrence(EventSeries $series, Event $template, string $date): Event
    {
        $tz = new \DateTimeZone($series->timezone ?: $template->timezone ?: 'America/New_York');

        $event = $template->replicate();
        $event->event_series_id = $series->id;
        $event->title = $series->title !== '' ? $series->title : $template->title;
        $event->slug = $this->uniqueSlug($event->title, $date);
        $event->status = 'draft';
        $event->creation_key = null;
        $event->event_date_iso = $date;
        $event->date_str = CarbonImmutable::parse($date, $tz)->format('l, F j, Y');
        $event->end_date_iso = null;

        // Keep the template's time of day and duration, re-anchored on the occurrence date.
        $startsAt = $template->starts_at ? Carbon::parse($template->starts_at)->setTimezone($tz) : null;
        $endsAt = $template->ends_at ? Carbon::parse($template->ends_at) : null;
        if ($startsAt) {
            $occurrenceStart = CarbonImmutable::parse($date.' '.$startsAt->format('H:i:s'), $tz);
            $duration = $endsAt ? max(0, $endsAt->getTimestamp() - Carbon::parse($template->starts_at)->getTimestamp()) : 0;
            $event->starts_at = $occurrenceStart->toDateTimeString();
            $event->ends_at = $duration > 0 ? $occurrenceStart->addSeconds($duration)->toDateTimeString() : null;
        } else {
            $event->starts_at = null;
            $event->ends_at = null;
        }

        $event->save();
        $this->cloneMenuItems($template, $event);

        return $event;
    }

    /** Carry the food menu onto each occurrence so the host does not re-enter it. */
    private function cloneMenuItems(Event $template, Event $occurrence): void
    {
        MenuItem::withoutGlobalScopes()
            ->where('event_id', $template->id)
            ->whereNull('deleted_at')
            ->get()
            ->each(function (MenuItem $item) use ($occurrence) {
                $copy = $item->replicate();
                $copy->event_id = $occurrence->id;
                $copy->organizer_id = $occurrence->organizer_id;
                $copy->save();
            });
    }

    /** Slugs are unique across all events; append the date (and a counter on the rare collision). */
    private function uniqueSlug(string $title, string $date): string
    {
        $base = Str::slug($title) ?: 'event';
        $slug = "{$base}-{$date}";
        $candidate = $slug;
        for ($i = 2; Event::withoutGlobalScopes()->where('slug', $candidate)->exists(); $i++) {
            $candidate = "{$slug}-{$i}";
        }

        return $candidate;
    }
}
