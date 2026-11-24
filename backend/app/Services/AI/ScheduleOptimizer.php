<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Event;
use App\Models\EventActivity;
use App\Models\EventPerformer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Schedule co-pilot: builds or optimises an event timeline, orders acts,
 * detects overlaps and produces a run-of-show document. The timeline engine
 * is deterministic (interval packing + rule heuristics); the AI provider,
 * when available, adds narrative ordering rationale and a polished run-of-show.
 */
final class ScheduleOptimizer
{
    /** Per-kind default durations (minutes) when the host does not supply one. */
    private const DEFAULT_DURATIONS = [
        'performance' => 45, 'dj_set' => 60, 'talk' => 30, 'food_service' => 120,
        'activity' => 30, 'ceremony' => 30, 'break' => 15,
    ];

    /** Kinds that benefit from headline placement rather than an opener slot. */
    private const HEADLINE_KINDS = ['performance', 'dj_set'];

    public function __construct(protected AICoPilotService $ai) {}

    /**
     * Turn a host's loose activity list into a conflict-free timeline.
     *
     * @param  array<int, array<string, mixed>>  $items  [{title, kind, duration_minutes?, performer_names?}]
     * @return array<string, mixed>
     */
    public function buildSchedule(Event $event, array $items, array $constraints = []): array
    {
        $timezone = (string) ($event->timezone ?: 'UTC');
        [$day, $openAt, $closeAt] = $this->window($event, $constraints, $timezone);

        $activities = $this->normaliseItems($items);
        $ordered = $this->orderActs($activities);

        $cursor = $openAt->copy();
        $schedule = [];
        $conflicts = [];

        foreach ($ordered as $index => $activity) {
            $duration = $activity['duration_minutes'];
            $start = $cursor->copy();
            $end = $start->copy()->addMinutes($duration);

            // Hard end of the window: shorten the last slot rather than overrun.
            if ($end->greaterThan($closeAt)) {
                $remaining = (int) max(1, $closeAt->diffInMinutes($start, false));
                if ($remaining < 10 && count($schedule) > 0) {
                    $conflicts[] = [
                        'type' => 'insufficient_time',
                        'message' => "Not enough time remains for \"{$activity['title']}\" ({$duration} min needed).",
                        'activity' => $activity['title'],
                    ];

                    continue;
                }
                $end = $closeAt->copy();
                $duration = (int) $start->diffInMinutes($end, false);
            }

            $schedule[] = [
                'order' => $index + 1,
                'title' => $activity['title'],
                'kind' => $activity['kind'],
                'kind_label' => EventActivity::KINDS[$activity['kind']] ?? ucfirst($activity['kind']),
                'performers' => $activity['performers'],
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
                'starts_local' => $start->copy()->setTimezone($timezone)->format('g:i A'),
                'ends_local' => $end->copy()->setTimezone($timezone)->format('g:i A'),
                'duration_minutes' => $duration,
                'stage' => $activity['stage'] ?? 'Main stage',
            ];

            // A short reset buffer between acts keeps the run of show humane.
            $cursor = $end->copy()->addMinutes($activity['kind'] === 'break' ? 0 : 5);
        }

        $runOfShow = $this->runOfShow($event, $schedule, $timezone);

        $aiNotes = $this->aiNotes($event, $schedule, $ordered);

        return [
            'event_id' => $event->id,
            'window' => [
                'opens_local' => $openAt->copy()->setTimezone($timezone)->format('g:i A'),
                'closes_local' => $closeAt->copy()->setTimezone($timezone)->format('g:i A'),
                'date' => $day,
            ],
            'schedule' => $schedule,
            'conflicts' => $conflicts,
            'run_of_show' => $runOfShow,
            'ai_enhanced' => $aiNotes !== null,
            'ai_notes' => $aiNotes,
        ];
    }

    /**
     * Check an existing saved schedule for overlaps and order problems.
     *
     * @param  Collection<int, EventActivity>  $activities
     * @return array<int, array<string, mixed>>
     */
    public function detectConflicts($activities): array
    {
        $sorted = $activities->sortBy('starts_at')->values();
        $conflicts = [];
        $previous = null;
        foreach ($sorted as $activity) {
            if ($previous !== null && $activity->starts_at->lessThan($previous->ends_at)) {
                $conflicts[] = [
                    'type' => 'overlap',
                    'message' => "\"{$activity->title}\" overlaps with \"{$previous->title}\".",
                    'activity_id' => $activity->id,
                    'overlaps_with' => $previous->id,
                ];
            }
            if ($activity->ends_at->lessThanOrEqualTo($activity->starts_at)) {
                $conflicts[] = [
                    'type' => 'invalid_duration',
                    'message' => "\"{$activity->title}\" must end after it starts.",
                    'activity_id' => $activity->id,
                ];
            }
            $previous = $activity;
        }

        // A headline act buried early in a long show is a common ordering issue.
        if ($sorted->count() > 3) {
            $headline = $sorted->first(function ($a) {
                if (! in_array($a->kind, self::HEADLINE_KINDS, true)) {
                    return false;
                }
                $title = mb_strtolower($a->title);

                return str_contains($title, 'headline') || str_contains($title, 'main act') || str_contains($title, 'special guest');
            });
            if ($headline !== null && $sorted->search(fn ($a) => $a->id === $headline->id) < (int) floor($sorted->count() / 2)) {
                $conflicts[] = [
                    'type' => 'ordering',
                    'message' => "\"{$headline->title}\" looks like a headline act but is scheduled in the first half; consider moving it later.",
                    'activity_id' => $headline->id,
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Suggest an ordering for the event's saved performers across a rough timeline.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggestPerformerOrder(Event $event): array
    {
        $performers = EventPerformer::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->orderBy('sort_order')->orderBy('name')->get();

        $ranked = $performers->sortByDesc(function (EventPerformer $p) {
            // Headline keywords rank higher; hosts/MCs open.
            $title = mb_strtolower($p->name.' '.$p->headline.' '.($p->bio ?? ''));
            $score = 0;
            foreach (['headline', 'special guest', 'main act', 'closing', 'final set'] as $k) {
                if (str_contains($title, $k)) {
                    $score += 10;
                }
            }

            return $score + match ($p->role) {
                'host' => -5, 'dj' => 3, 'band' => 4, 'performer' => 5, 'speaker' => 2, default => 0,
            };
        })->values();

        return $ranked->map(fn (EventPerformer $p, int $i) => [
            'performer_id' => $p->id,
            'name' => $p->name,
            'role' => $p->roleLabel(),
            'suggested_slot' => $i === 0 ? 'Opener / welcome' : ($i === $ranked->count() - 1 ? 'Closer / finale' : 'Middle of show'),
        ])->all();
    }

    // ------------------------------------------------------------------

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon} date (Y-m-d), open, close instants (UTC)
     */
    private function window(Event $event, array $constraints, string $timezone): array
    {
        $date = $constraints['date'] ?? ($event->event_date_iso ?? $event->starts_at?->copy()->setTimezone($timezone)->toDateString() ?? now()->setTimezone($timezone)->toDateString());
        $openLocal = $constraints['doors_open'] ?? $constraints['start_time'] ?? $event->doors_open_time ?? $event->start_time ?? '18:00';
        $closeLocal = $constraints['end_time'] ?? $event->end_time ?? $event->starts_at?->copy()->addHours(4)->setTimezone($timezone)->format('H:i') ?? '23:00';

        $openAt = Carbon::parse("{$date} {$openLocal}", $timezone)->utc();
        $closeAt = Carbon::parse("{$date} {$closeLocal}", $timezone)->utc();
        if ($closeAt->lessThanOrEqualTo($openAt)) {
            $closeAt->addDay(); // Runs past midnight.
        }

        return [$date, $openAt, $closeAt];
    }

    /**
     * @return array<int, array{title: string, kind: string, duration_minutes: int, performers: array<int, string>, stage: ?string}>
     */
    private function normaliseItems(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item) || blank($item['title'] ?? null)) {
                continue;
            }
            $kind = (string) ($item['kind'] ?? 'activity');
            if (! isset(EventActivity::KINDS[$kind])) {
                $kind = 'activity';
            }
            $duration = (int) ($item['duration_minutes'] ?? self::DEFAULT_DURATIONS[$kind] ?? 30);
            $duration = max(5, min(480, $duration));
            $performers = array_values(array_filter(array_map('strval', (array) ($item['performer_names'] ?? []))));
            $out[] = [
                'title' => trim((string) $item['title']),
                'kind' => $kind,
                'duration_minutes' => $duration,
                'performers' => $performers,
                'stage' => isset($item['stage']) ? (string) $item['stage'] : null,
            ];
        }

        return $out;
    }

    /**
     * Order acts for flow: welcomes/openers first, breaks between headline blocks,
     * food service early enough to cover dinner, headline acts late.
     *
     * @param  array<int, array<string, mixed>>  $activities
     * @return array<int, array<string, mixed>>
     */
    private function orderActs(array $activities): array
    {
        $rank = function (array $a): int {
            return match ($a['kind']) {
                'ceremony' => 0,
                'activity' => 1,
                'talk' => 2,
                'dj_set' => 3,
                'performance' => 4,
                'food_service' => 5,
                'break' => 6,
                default => 2,
            };
        };
        usort($activities, fn ($a, $b) => $rank($a) <=> $rank($b) ?: strcmp($a['title'], $b['title']));

        // Move food service to ~1 hour after doors so dinner lands early.
        $food = array_values(array_filter($activities, fn ($a) => $a['kind'] === 'food_service'));
        $rest = array_values(array_filter($activities, fn ($a) => $a['kind'] !== 'food_service'));
        $insertAt = min(2, count($rest));
        array_splice($rest, $insertAt, 0, $food);

        // Ensure a break exists between the first and second half of headline acts.
        $hasBreak = collect($rest)->contains(fn ($a) => $a['kind'] === 'break');
        if (! $hasBreak && count($rest) >= 4) {
            $mid = (int) floor(count($rest) / 2);
            array_splice($rest, $mid, 0, [['title' => 'Intermission', 'kind' => 'break', 'duration_minutes' => 15, 'performers' => [], 'stage' => null]]);
        }

        return $rest;
    }

    /**
     * @param  array<int, array<string, mixed>>  $schedule
     */
    private function runOfShow(Event $event, array $schedule, string $timezone): string
    {
        $lines = ["RUN OF SHOW — {$event->title}", str_repeat('=', 40), ''];
        foreach ($schedule as $slot) {
            $who = $slot['performers'] !== [] ? ' ('.implode(', ', $slot['performers']).')' : '';
            $lines[] = sprintf('%s–%s  %-22s %s%s', $slot['starts_local'], $slot['ends_local'], $slot['kind_label'], $slot['title'], $who);
        }

        return implode("\n", $lines);
    }

    private function aiNotes(Event $event, array $schedule, array $ordered): ?string
    {
        if (! $this->ai->available()) {
            return null;
        }

        return $this->ai->complete('schedule_notes',
            'You are an event schedule consultant. Given an event and its timeline, give 3-5 short practical notes on flow, pacing and crowd energy. Plain text, one note per line, no preamble.',
            json_encode([
                'event' => $event->only(['title', 'category', 'date_str', 'time_str', 'venue_name']),
                'timeline' => array_map(fn ($s) => $s['starts_local'].'-'.$s['ends_local'].' '.$s['title'], $schedule),
            ]),
            ['max_tokens' => 400, 'temperature' => 0.5]);
    }
}
