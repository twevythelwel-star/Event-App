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
 * "A followed organizer published a new event." Sent only to users who explicitly
 * clicked Follow on this organizer; suppressed when the user turned off
 * "News and promotions" ('marketing') in Settings → Notifications.
 */
class OrganizerEventPublishedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Event $event) {}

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
        $where = collect([$event->venue_name, $event->city])->filter()->implode(', ');

        return (new MailMessage)
            ->subject("New event from an organizer you follow: {$event->title}")
            ->greeting('Hello '.($notifiable->name ?? 'there').',')
            ->line("**{$event->organizer_name}** just published **{$event->title}**".($where ? " at {$where}" : '').'.')
            ->line("**When:** {$date}".($event->time_str ? " · {$event->time_str}" : ''))
            ->action('View the event', route('events.show', $event->id))
            ->line('You are receiving this because you follow this organizer. Turn off News and promotions in Settings → Notifications to stop these emails.')
            ->salutation('— EventBite');
    }
}
