<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\Order;
use App\Services\Notifications\NotificationService;
use Illuminate\Console\Command;

/**
 * Automatically remind ticket holders before their event. Runs hourly; each
 * (order, event) pair is reminded at most once via the 'auto:{event}' idempotency
 * suffix, and users who disabled event reminders in Settings are skipped by
 * NotificationService::queueForOrder.
 */
class SendEventReminders extends Command
{
    protected $signature = 'tickets:send-event-reminders {--hours=24 : Send reminders for events starting within this many hours}';

    protected $description = 'Queue event reminders for orders on events starting soon';

    public function handle(): int
    {
        $horizon = now()->addHours((int) $this->option('hours'));

        $events = Event::withoutGlobalScopes()
            ->where('status', 'published')
            ->whereNotNull('starts_at')
            ->where('starts_at', '>', now())
            ->where('starts_at', '<=', $horizon)
            ->get(['id', 'organizer_id']);

        $sent = 0;
        foreach ($events as $event) {
            Order::withoutGlobalScopes()
                ->with('user')
                ->where('event_id', $event->id)
                ->whereNotIn('status', ['refunded', 'rejected'])
                ->get()
                ->filter(fn (Order $order) => $order->status === 'paid' || $order->authorized_unpaid)
                ->each(function (Order $order) use ($event, &$sent) {
                    $created = app(NotificationService::class)
                        ->queueForOrder($order, 'event_reminders', [], 'auto:'.$event->id);
                    $sent += count($created);
                });
        }

        $this->info("Queued {$sent} event reminder(s) for {$events->count()} upcoming event(s).");

        return self::SUCCESS;
    }
}
