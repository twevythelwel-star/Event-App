<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\NotificationLog;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Guest order confirmation: receipt plus the private tracking link that lets a
 * guest (no account) view order status and their ticket QR code. Sent through
 * SendNotificationJob so it shares the notification_logs idempotency and retries.
 */
class GuestOrderConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly NotificationLog $log,
        public readonly ?array $receipt = null,
        public readonly ?string $receiptText = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->log->email_subject ?: 'EventBite: Order received',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.guest-order-confirmation',
            text: 'emails.guest-order-confirmation-text',
            with: [
                'trackingUrl' => $this->trackingUrl(),
            ],
        );
    }

    /**
     * The private guest tracking URL carried in the notification message. The raw
     * token only ever exists inside that message (it is hashed in the database),
     * so the email reuses exactly the link the guest was sent.
     */
    public function trackingUrl(): ?string
    {
        if (preg_match('~https?://\S+~', (string) $this->log->message, $m) === 1) {
            return rtrim($m[0], '.,)');
        }

        return null;
    }

    public function ticketUrl(): ?string
    {
        // The ticket lives behind the same tracking token; the tracking page links to it.
        return $this->trackingUrl();
    }
}
