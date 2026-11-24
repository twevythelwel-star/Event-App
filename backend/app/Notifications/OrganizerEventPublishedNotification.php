<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use App\Services\AccountSettingsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "A followed organizer published a new event." This is promotional-adjacent,
 * so it is gated by the user's 'marketing' notification preference — a user who
 * turned those off is not mailed.
 */
class OrganizerEventPublishedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Event $event) {}

    public function via(object $notifiable): array
    {
        if ($notifiable instanceof User
            && ! AccountSettingsService::wantsNotification($notifiable, 'marketing')) {
            return [];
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
