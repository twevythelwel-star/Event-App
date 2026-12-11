<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\GuestOrderConfirmation;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Services\AccountSettingsService;
use App\Services\Notifications\NotificationNotSent;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\TwilioSmsSender;
use App\Services\Notifications\WebPush\WebPushSender;
use App\Services\ReceiptService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Message;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Delivers one notification_logs entry through its real provider.
 *
 * Status rules: 'sent' means the provider accepted the message; only the provider's delivery callback
 * may set 'delivered'. Temporary errors are retried with backoff; permanent ones (no provider configured,
 * invalid number, opted-out recipient) fail immediately with the reason recorded.
 */
class SendNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** Seconds between attempts. */
    public array $backoff = [30, 120, 600];

    public function __construct(
        public string $notificationLogId
    ) {}

    public function handle(TwilioSmsSender $sms, WebPushSender $push): void
    {
        $log = NotificationLog::withoutGlobalScopes()->find($this->notificationLogId);
        if (! $log) {
            return;
        }

        // Retries must never send the same message twice
        if (in_array($log->status, ['sent', 'delivered'], true)) {
            $log->retry_suppressed = true;
            $log->logAttempt($log->status, 'Duplicate send suppressed: message already accepted by the provider.');

            return;
        }

        if (NotificationService::isMarketingTrigger($log->trigger)) {
            $order = $log->order_id ? Order::withoutGlobalScopes()->with('user')->find($log->order_id) : null;
            if (! $order?->user || ! AccountSettingsService::wantsNotification($order->user, 'marketing')) {
                $reason = 'Suppressed because marketing consent was withdrawn before delivery.';
                $log->status = 'failed';
                $log->failure_reason = $reason;
                $log->save();
                $log->logAttempt('failed', $reason);

                return;
            }
        }

        $log->retry_count = $this->attempts();
        $log->save();

        try {
            $providerId = match ($log->channel) {
                'sms' => $sms->send($log->recipient, $log->message),
                'email' => $this->sendEmail($log),
                'web_push' => $push->sendToUser((int) $log->recipient, [
                    'title' => (string) $log->title,
                    'body' => (string) $log->message,
                    'url' => $log->order_id ? route('tickets.show', $log->order_id) : route('wallet.index'),
                    'tag' => $log->order_id ? 'order-'.$log->order_id.'-'.$log->trigger : null,
                ], in_array($log->trigger, NotificationService::URGENT_PUSH_TRIGGERS, true) ? 'high' : 'normal'),
                default => throw new NotificationNotSent("Channel '{$log->channel}' is not supported."),
            };
        } catch (NotificationNotSent $e) {
            $this->markFailed($log, $e->getMessage());

            return;
        } catch (\Throwable $e) {
            $finalAttempt = $this->attempts() >= $this->tries;
            $log->logAttempt('failed', "Attempt {$this->attempts()} failed: {$e->getMessage()}".($finalAttempt ? '' : ' Will retry.'));
            if ($finalAttempt) {
                $this->markFailed($log, $e->getMessage());

                return;
            }

            throw $e;
        }

        $log->status = 'sent';
        $log->provider_message_id = $providerId;
        $log->sent_at = now();
        $log->failure_reason = null;
        $log->save();
        $log->logAttempt('sent', "Accepted by {$log->provider}".($providerId ? " (ID {$providerId})" : '').'. Awaiting delivery confirmation.');
    }

    private function sendEmail(NotificationLog $log): ?string
    {
        // Receipt emails carry the order's itemized receipt as it stands when the email goes out.
        $receipt = null;
        if (in_array($log->trigger, NotificationService::RECEIPT_TRIGGERS, true) && $log->order_id) {
            $order = Order::withoutGlobalScopes()->find($log->order_id);
            $receipt = $order ? app(ReceiptService::class)->forOrder($order) : null;
        }

        $receiptText = $receipt ? app(ReceiptService::class)->toText($receipt) : null;
        $unsubscribeUrl = null;
        if (NotificationService::isMarketingTrigger($log->trigger) && $log->order_id) {
            $orderForConsent = Order::withoutGlobalScopes()->with('user')->find($log->order_id);
            if ($orderForConsent?->user) {
                $unsubscribeUrl = URL::temporarySignedRoute(
                    'notifications.unsubscribe.confirm',
                    now()->addYears(5),
                    ['user' => $orderForConsent->user_id]
                );
            }
        }

        // Guest order confirmations get a dedicated email with the private tracking link.
        if ($log->trigger === 'guest_order_confirmation' && $log->order_id) {
            $guestOrder = Order::withoutGlobalScopes()->find($log->order_id);
            if ($guestOrder) {
                Mail::to($log->recipient, $log->customer_name)
                    ->send(new GuestOrderConfirmation($guestOrder, $log, $receipt, $receiptText));

                return null;
            }
        }

        $data = ['log' => $log, 'receipt' => $receipt, 'receiptText' => $receiptText, 'unsubscribeUrl' => $unsubscribeUrl];
        $sent = Mail::send(['html' => 'emails.notification', 'text' => 'emails.notification-text'], $data, function (Message $message) use ($log, $unsubscribeUrl) {
            $message->to($log->recipient, $log->customer_name)
                ->subject($log->email_subject ?: "EventBite: {$log->title}");
            $message->getHeaders()->addTextHeader('X-Idempotency-Key', $log->idempotency_key);
            if ($unsubscribeUrl !== null) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        });

        return $sent?->getMessageId();
    }

    private function markFailed(NotificationLog $log, string $reason): void
    {
        $log->status = 'failed';
        $log->failure_reason = $reason;
        $log->save();
        $log->logAttempt('failed', $reason);
    }
}
