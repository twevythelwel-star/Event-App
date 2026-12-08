<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\AccountSetting;
use App\Models\Event;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Abandoned-cart recovery: a signed-in buyer picked tickets, the checkout hold
 * lapsed and no order followed. One email invites them back to checkout.
 * Suppressed when the user turned off "News and promotions" ('marketing').
 */
class AbandonedCheckoutNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Event $event, private readonly int $ticketCount) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof User) {
            $storedMarketing = AccountSetting::where('user_id', $notifiable->id)
                ->where('category', 'notifications')
                ->where('setting_key', 'marketing')
                ->value('setting_value');
            if ($storedMarketing !== null && ! filter_var($storedMarketing, FILTER_VALIDATE_BOOLEAN)) {
                return [];
            }
        }

        return ! empty($notifiable->email) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $event = $this->event;
        $date = $event->date_str ?? ($event->starts_at?->format('l, F j, Y') ?? 'Date TBA');
        $tickets = $this->ticketCount === 1 ? '1 ticket' : "{$this->ticketCount} tickets";

        return (new MailMessage)
            ->subject("Still going to {$event->title}?")
            ->greeting('Hello '.($notifiable->name ?? 'there').',')
            ->line("You picked {$tickets} for **{$event->title}** but didn't finish checking out, so they went back on sale.")
            ->line("**When:** {$date}".($event->time_str ? " · {$event->time_str}" : ''))
            ->action('Finish checking out', route('checkout.tickets', $event))
            ->line('Tickets are not reserved until you place your order. Turn off News and promotions in Settings → Notifications to stop these emails.')
            ->salutation('— EventBite');
    }
}
