<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\Order;
use App\Models\TicketHold;
use App\Models\User;
use App\Notifications\AbandonedCheckoutNotification;
use App\Services\Notifications\NotificationService;
use App\Support\TicketLifecycle;
use Illuminate\Console\Command;

/**
 * Abandoned-checkout recovery, in two passes:
 *
 * 1. Unpaid orders: an order still awaiting payment gets one reminder while
 *    its reservation is still open, so the buyer can pay before the tickets
 *    go back on sale (the reservation expiry job releases them at
 *    reservation_expires_at). Orders whose payment was already submitted are
 *    waiting on the organizer, not the buyer, and are left alone.
 * 2. Abandoned carts: a signed-in buyer's checkout hold lapsed and no order
 *    followed; they get one "finish checking out" email per event.
 */
class SendCheckoutReminders extends Command
{
    protected $signature = 'orders:send-checkout-reminders
        {--minutes=5 : Remind about unpaid orders placed at least this many minutes ago}
        {--cart-hours=24 : Only recover carts abandoned within this many hours}';

    protected $description = 'Remind buyers about unpaid orders and abandoned checkouts';

    public function handle(): int
    {
        $sentOrders = $this->remindUnpaidOrders((int) $this->option('minutes'));
        $sentCarts = $this->recoverAbandonedCarts((int) $this->option('cart-hours'));

        $this->info("Sent {$sentOrders} unpaid-order reminder(s) and {$sentCarts} abandoned-cart email(s).");

        return self::SUCCESS;
    }

    private function remindUnpaidOrders(int $minutes): int
    {
        $orders = Order::withoutGlobalScopes()
            ->where('status', 'awaiting_payment')
            ->whereNull('hold_reminder_sent_at')
            ->where('total_minor', '>', 0)
            ->where(fn ($query) => $query->whereNull('authorized_unpaid')->orWhere('authorized_unpaid', false))
            ->where('created_at', '<=', now()->subMinutes(max(0, $minutes)))
            ->whereNotNull('reservation_expires_at')
            ->where('reservation_expires_at', '>', now())
            ->limit(200)
            ->get();

        $sent = 0;
        foreach ($orders as $order) {
            try {
                $created = app(NotificationService::class)
                    ->queueForOrder($order, 'checkout_reminder', [], 'auto');
                // Empty means the reminder already went out (idempotency) or the
                // order has no reachable contact — either way it is done.
                $order->forceFill(['hold_reminder_sent_at' => now()])->save();
                $sent += count($created);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function recoverAbandonedCarts(int $hours): int
    {
        $groups = TicketHold::query()
            ->where('source', 'checkout')
            ->whereNotNull('user_id')
            ->whereNull('recovery_sent_at')
            ->where('expires_at', '<=', now())
            ->where('expires_at', '>', now()->subHours(max(1, $hours)))
            ->get()
            ->groupBy(fn (TicketHold $hold) => $hold->user_id.'|'.$hold->event_id)
            ->take(200);

        $sent = 0;
        foreach ($groups as $holds) {
            /** @var TicketHold $first */
            $first = $holds->first();
            try {
                $user = User::find($first->user_id);
                $event = Event::withoutGlobalScopes()->find($first->event_id);
                $boughtSince = Order::withoutGlobalScopes()
                    ->where('event_id', $first->event_id)
                    ->where('user_id', $first->user_id)
                    ->where('created_at', '>=', $holds->min('created_at'))
                    ->exists();

                $shouldEmail = $user !== null && $event !== null && ! $boughtSince
                    && $event->status === 'published' && $event->is_ordering_open
                    && ! TicketLifecycle::eventIsOver($event);

                if ($shouldEmail) {
                    $user->notify(new AbandonedCheckoutNotification($event, (int) $holds->sum('quantity')));
                    $sent++;
                }
            } catch (\Throwable $e) {
                report($e);
            }

            // One attempt per abandoned cart, whether or not it was worth emailing.
            TicketHold::whereIn('id', $holds->pluck('id'))->update(['recovery_sent_at' => now()]);
        }

        return $sent;
    }
}
