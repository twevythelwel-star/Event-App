<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TenantRole;
use App\Models\Event;
use App\Models\EventInquiry;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * Rate-limited pre-purchase "Contact the Organizer" relay. Lets prospective
 * attendees ask questions before buying without scraping or exposing host emails.
 */
class EventInquiryController extends Controller
{
    public function store(Request $request, string $eventId): RedirectResponse
    {
        $event = Event::withoutGlobalScopes()
            ->where('status', 'published')
            ->where(fn ($q) => $q->whereKey($eventId)->orWhere('slug', $eventId))
            ->firstOrFail();

        // Silent honeypot rejection for bots filling hidden fields.
        if (filled($request->input('website_confirm'))) {
            return back()->with('status', 'Your message was sent to the organizer.');
        }

        $data = $request->validate([
            'sender_name' => ['required', 'string', 'min:2', 'max:120'],
            'sender_email' => ['required', 'email', 'max:190'],
            'subject' => ['required', 'string', 'min:3', 'max:160'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $inquiry = EventInquiry::create([
            'event_id' => (string) $event->id,
            'organizer_id' => (string) $event->organizer_id,
            'user_id' => $request->user()?->id,
            'sender_name' => trim((string) $data['sender_name']),
            'sender_email' => strtolower(trim((string) $data['sender_email'])),
            'subject' => trim((string) $data['subject']),
            'message' => trim((string) $data['message']),
            'ip_address' => $request->ip(),
            'status' => 'sent',
        ]);

        $recipientEmail = trim((string) ($event->organizer_email ?? ''));
        if ($recipientEmail === '' && $event->organizer_id) {
            $ownerUserId = OrganizerUser::where('organizer_id', $event->organizer_id)
                ->where('role', TenantRole::EVENT_OWNER->value)
                ->where('is_active', true)
                ->value('user_id');
            $recipientEmail = $ownerUserId ? (string) (User::whereKey($ownerUserId)->value('email') ?? '') : '';
        }

        if ($recipientEmail !== '' && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::raw(
                    "New question about {$event->title}\n\nFrom: {$inquiry->sender_name} <{$inquiry->sender_email}>\nSubject: {$inquiry->subject}\n\n{$inquiry->message}\n\n— Relayed via EventBite",
                    function ($mail) use ($recipientEmail, $event, $inquiry): void {
                        $mail->to($recipientEmail)
                            ->replyTo($inquiry->sender_email, $inquiry->sender_name)
                            ->subject("[EventBite Question] {$event->title}: {$inquiry->subject}");
                    }
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        AuditLogService::log(
            action: 'event_inquiry_submitted',
            targetEntity: 'event_inquiries',
            targetId: (string) $inquiry->id,
            details: "Pre-purchase inquiry submitted for event {$event->id} ({$inquiry->subject}).",
            actor: $request->user(),
            organizerId: (string) $event->organizer_id,
            eventId: (string) $event->id,
        );

        return back()->with('status', 'Your question has been sent to the organizer — they will reply to '.$inquiry->sender_email.'.');
    }
}
