<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\EventLifecycle;
use App\Models\Event;
use App\Models\User;
use App\Services\AuditLogService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marks events completed (decision 0012): automatically once their resolved end has passed, or by hand by a host who
 * manages the event or an administrator (EventPolicy::complete).
 *
 * Completion stamps `completed_at` and closes ordering; the status stays "published". Only a published event that is
 * not yet completed is ever stamped, so drafts, unpublished and cancelled events are left alone, and running the
 * scheduler again changes nothing. Each stamp is one conditional update, so two runs (or a run and a host) racing on
 * the same event complete and audit it once.
 */
final class EventCompletion
{
    private const CHUNK = 200;

    /** Completes every published event whose end has passed; the start alone never completes one. */
    public function completeEnded(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $completed = 0;

        // Rows without a stored ends_at but with an end time are read through EventSchedule. Their local start date
        // is at most a day ahead of UTC, which bounds the search; the exact end is checked below.
        Event::allTenants()
            ->where('status', 'published')
            ->whereNull('completed_at')
            ->where(fn ($q) => $q->where('ends_at', '<=', $now)
                ->orWhere(fn ($legacy) => $legacy->whereNull('ends_at')->whereNotNull('end_time')->where('end_time', '!=', '')
                    ->whereNotNull('event_date_iso')->where('event_date_iso', '<=', $now->copy()->addDay()->toDateString())))
            ->chunkById(self::CHUNK, function (Collection $events) use ($now, &$completed): void {
                foreach ($events as $event) {
                    $endsAt = EventLifecycle::endsAt($event);
                    if ($endsAt === null || $endsAt->greaterThan($now)) {
                        continue;
                    }
                    if ($this->stamp($event, $now, null, "Event '{$event->title}' completed automatically: it ended at {$endsAt->toIso8601String()}.")) {
                        $completed++;
                    }
                }
            });

        return $completed;
    }

    /**
     * Marks a started event completed by hand, for one that ended early or has no end time.
     *
     * @throws AuthorizationException when the actor may not complete this event
     * @throws \InvalidArgumentException when the event is not live (not started, already completed, or not published)
     */
    public function markCompleted(User $actor, Event $event, ?string $reason = null): Event
    {
        Gate::forUser($actor)->authorize('complete', $event);

        $lifecycle = EventLifecycle::of($event);
        if ($event->completed_at !== null) {
            throw new \InvalidArgumentException("'{$event->title}' is already marked completed.");
        }
        if ($event->status !== 'published') {
            throw new \InvalidArgumentException("Only a published event can be marked completed. '{$event->title}' is {$lifecycle->label()}.");
        }
        if ($lifecycle === EventLifecycle::UPCOMING) {
            throw new \InvalidArgumentException("'{$event->title}' has not started yet. Cancel it instead if it will not take place.");
        }

        $details = "Event '{$event->title}' marked completed by hand".($reason !== null && trim($reason) !== '' ? ': '.trim($reason) : '.');
        if (! $this->stamp($event, now(), $actor, $details)) {
            throw new \InvalidArgumentException("'{$event->title}' is already marked completed.");
        }

        return $event->refresh();
    }

    private function stamp(Event $event, CarbonInterface $at, ?User $actor, string $details): bool
    {
        return DB::transaction(function () use ($event, $at, $actor, $details): bool {
            $updated = Event::allTenants()->whereKey($event->id)->where('status', 'published')->whereNull('completed_at')
                ->update(['completed_at' => $at, 'is_ordering_open' => false, 'updated_at' => now()]);
            if ($updated === 0) {
                return false;
            }
            AuditLogService::log(action: 'event_completed', targetEntity: 'events', targetId: (string) $event->id, details: $details,
                actor: $actor, organizerId: (string) $event->organizer_id, eventId: (string) $event->id);

            return true;
        });
    }
}
