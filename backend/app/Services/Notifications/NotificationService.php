<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Jobs\SendNotificationJob;
use App\Models\Event;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PushSubscription;
use App\Services\AccountSettingsService;
use App\Services\Notifications\WebPush\WebPushSender;
use App\Services\ReceiptService;
use App\Support\Money;
use App\Support\PaymentStatusPresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns order lifecycle moments into customer messages (SMS to the order's phone, email when the
 * order has one), records each in notification_logs and queues it for real delivery.
 *
 * Each (order, moment, channel) is sent at most once thanks to a deterministic idempotency key, and a
 * notification problem never breaks the business action that triggered it.
 */
class NotificationService
{
    public const TRIGGERS = [
        'order_received',
        'restaurant_order_received', // Food order placed against a restaurant profile (no event)
        'guest_order_confirmation', // Guest checkout: order received + private tracking link
        'payment_awaiting_verification',
        'payment_verified',      // "Payment confirmed"
        'payment_rejected',      // "Payment failed": a manual payment could not be verified
        'cash_receipt_recorded',
        'ticket_issued',
        'event_updated',
        'event_reminders',
        'refund_requested',
        'refund_completed',
        'pickup_instructions',   // "Food ready for pickup"
        'order_collection_completed',
        'ticket_reissued',       // "Your ticket QR was replaced"
        'ticket_revoked',        // "Your ticket QR was deactivated"
        'order_status_update',   // "Your order is confirmed / being prepared / picked up"
        'host_announcement',     // Host-published event update (feed post) pushed to buyers
        'host_appreciation',     // Host thank-you message to attendees (personal or public)
        'checkout_reminder',     // "Your tickets are waiting — complete payment"
        'gate_admitted',         // "Your ticket was just scanned at the gate" (lock-screen only)
        'resale_listed',         // "Your ticket is listed for face-value resale"
        'resale_sold',           // "Your resale ticket sold — refund requested"
        'post_event_survey',     // "How was the event?" NPS survey link (signed; guests too)
        'reengagement_offer',    // Come-back code for the organizer's next event (opted-in accounts only)
    ];

    /** Moments also sent as a lock-screen Web Push to the buyer's subscribed browsers. */
    public const PUSH_TRIGGERS = [
        'pickup_instructions', 'order_status_update', 'ticket_issued', 'ticket_reissued', 'ticket_revoked',
        'host_announcement', 'host_appreciation', 'gate_admitted', 'resale_sold',
    ];

    /** Moments that are only worth a lock-screen alert, never an SMS or email. */
    public const PUSH_ONLY_TRIGGERS = ['gate_admitted'];

    /** Messages that promote an organizer or another event and require explicit marketing consent. */
    public const MARKETING_TRIGGERS = ['host_announcement', 'host_appreciation', 'reengagement_offer'];

    /** Lock-screen alerts the buyer should see right away (push "Urgency: high"). */
    public const URGENT_PUSH_TRIGGERS = ['pickup_instructions', 'gate_admitted', 'ticket_revoked'];

    /** Messages that say money was received. They are only ever sent for an order whose payment is settled. */
    public const REQUIRES_SETTLED_PAYMENT = ['payment_verified', 'ticket_issued'];

    /** Emails for these moments carry the full itemized receipt. */
    public const RECEIPT_TRIGGERS = ['order_received', 'guest_order_confirmation', 'payment_verified', 'ticket_issued', 'cash_receipt_recorded', 'refund_completed'];

    /** Order states that still hold a valid ticket, so the customer should hear about event changes. */
    private const LIVE_ORDER_STATUSES = ['awaiting_payment', 'payment_submitted', 'under_verification', 'partially_paid', 'paid', 'partially_refunded'];

    /**
     * The payment is now settled: confirm it, then issue the ticket. The order's state is checked again by
     * queueForOrder, so this can never confirm money that was not verified.
     */
    public static function paymentSettled(Order $order): void
    {
        self::notifyOrder($order, 'payment_verified');
        // Only orders with ticket lines issue tickets; restaurant orders have none.
        if ($order->items()->where('line_type', OrderItem::TICKET)->exists()) {
            self::notifyOrder($order, 'ticket_issued');
        }
    }

    /** Event fields whose change ticket holders need to hear about: when and where. */
    public const EVENT_NOTICE_FIELDS = ['event_date_iso', 'date_str', 'time_str', 'timezone', 'venue_name', 'street_address', 'city', 'state_code', 'zip_code'];

    /**
     * Compare an event's when-and-where before and after a save, and message ticket holders if it changed.
     *
     * @param  array<string, mixed>  $before  $event->only(EVENT_NOTICE_FIELDS) taken before the save
     */
    public static function afterEventSaved(Event $event, array $before): int
    {
        $changes = [];
        foreach (self::EVENT_NOTICE_FIELDS as $field) {
            $old = trim((string) ($before[$field] ?? ''));
            $new = trim((string) ($event->{$field} ?? ''));
            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        try {
            return self::eventUpdated($event, $changes);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Tell everyone holding a live order for this event that its date, time or place changed.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  field => [before, after]
     */
    public static function eventUpdated(Event $event, array $changes): int
    {
        if ($changes === [] || $event->status !== 'published') {
            return 0;
        }
        // One message per distinct change, so saving the same values twice does not message twice.
        $suffix = substr(sha1(json_encode(array_map(fn ($pair) => $pair[1], $changes))), 0, 16);
        $count = 0;
        Order::withoutGlobalScopes()->where('event_id', $event->id)->whereIn('status', self::LIVE_ORDER_STATUSES)
            ->each(function (Order $order) use ($changes, $suffix, &$count) {
                self::notifyOrder($order, 'event_updated', ['changes' => array_keys($changes)], $suffix);
                $count++;
            });

        return $count;
    }

    /**
     * Safe entry point for business services: never throws.
     *
     * @param  array<string, mixed>  $context  Extra details for the message (e.g. cash amount, receipt number)
     */
    public static function notifyOrder(Order $order, string $trigger, array $context = [], ?string $uniqueSuffix = null): void
    {
        try {
            app(self::class)->queueForOrder($order, $trigger, $context, $uniqueSuffix);
        } catch (\Throwable $e) {
            if (function_exists('report')) {
                report($e);
            }
        }
    }

    /**
     * @return NotificationLog[] The log entries created (already-sent duplicates are skipped)
     */
    public function queueForOrder(Order $order, string $trigger, array $context = [], ?string $uniqueSuffix = null): array
    {
        if (! in_array($trigger, self::TRIGGERS, true)) {
            throw new \InvalidArgumentException("Unknown notification trigger '{$trigger}'.");
        }
        // Payment-confirmed messaging only when the payment really is verified, whatever the caller thought.
        if (in_array($trigger, self::REQUIRES_SETTLED_PAYMENT, true) && ! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            return [];
        }
        // Optional categories honor the account's notification preferences (Settings → Notifications).
        // Marketing messages require an opted-in account; guests have no recorded marketing consent.
        if (in_array($trigger, self::MARKETING_TRIGGERS, true)) {
            $order->loadMissing('user');
            if (! $order->user || ! AccountSettingsService::wantsNotification($order->user, 'marketing')) {
                return [];
            }
        }
        if ($trigger === 'event_reminders' && $order->user_id
            && ! AccountSettingsService::wantsNotification($order->user, 'event_reminders')) {
            return [];
        }

        $order->loadMissing('event');
        [$title, $text] = $this->compose($order, $trigger, $context);

        $targets = [];
        if (! in_array($trigger, self::PUSH_ONLY_TRIGGERS, true)) {
            if (trim((string) $order->customer_phone) !== '') {
                $targets['sms'] = $order->customer_phone;
            }
            if (filter_var($order->email, FILTER_VALIDATE_EMAIL)) {
                $targets['email'] = $order->email;
            }
        }
        // Lock-screen alerts reach the account's subscribed browsers (recipient: the user id).
        if ($order->user_id && in_array($trigger, self::PUSH_TRIGGERS, true) && WebPushSender::configured()
            && PushSubscription::where('user_id', $order->user_id)->exists()) {
            $targets['web_push'] = (string) $order->user_id;
        }

        $created = [];
        foreach ($targets as $channel => $recipient) {
            $key = "order:{$order->id}:{$trigger}:{$channel}".($uniqueSuffix ? ":{$uniqueSuffix}" : '');
            $message = $channel === 'sms' && in_array($trigger, self::MARKETING_TRIGGERS, true)
                ? $text.' Reply STOP to opt out.'
                : $text;

            $log = NotificationLog::withoutGlobalScopes()->firstOrCreate(['idempotency_key' => $key], [
                'organizer_id' => $order->organizer_id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'ticket_code' => $order->ticket_code,
                'customer_name' => $order->customer_name,
                'recipient' => $recipient,
                'channel' => $channel,
                'trigger' => $trigger,
                'title' => $title,
                'message' => $message,
                'email_subject' => $channel === 'email' ? "EventBite: {$title}" : null,
                'status' => 'queued',
                'provider' => match ($channel) {
                    'sms' => 'Twilio SMS',
                    'web_push' => 'Web Push (VAPID)',
                    default => 'Email ('.config('mail.default').')',
                },
                'retry_count' => 0,
                'queued_at' => now(),
                'attempts_history' => [['timestamp' => now()->toIso8601String(), 'status' => 'queued', 'note' => 'Queued for delivery.']],
            ]);

            if ($log->wasRecentlyCreated) {
                self::dispatchAfterCommit($log->id);
                $created[] = $log;
            }
        }

        return $created;
    }

    /**
     * Queue a failed message again (hosts can retry from the dashboard).
     */
    public function retry(NotificationLog $log): NotificationLog
    {
        if ($log->status !== 'failed') {
            throw new \InvalidArgumentException("Only failed messages can be retried (this one is {$log->status}).");
        }
        if (in_array($log->trigger, self::MARKETING_TRIGGERS, true)) {
            $order = $log->order_id ? Order::withoutGlobalScopes()->with('user')->find($log->order_id) : null;
            if (! $order?->user || ! AccountSettingsService::wantsNotification($order->user, 'marketing')) {
                throw new \InvalidArgumentException('This customer has opted out of marketing messages.');
            }
        }

        $log->status = 'queued';
        $log->failure_reason = null;
        // A retry is a new message; never let it be mistaken for the previous attempt
        $log->provider_message_id = null;
        $log->sent_at = null;
        $log->queued_at = now();
        $log->save();
        $log->logAttempt('queued', 'Retry requested by host.');

        self::dispatchAfterCommit($log->id);

        return $log->fresh();
    }

    public static function isMarketingTrigger(string $trigger): bool
    {
        return in_array($trigger, self::MARKETING_TRIGGERS, true);
    }

    /**
     * Queue the send once the surrounding transaction commits. On the sync queue the job runs right
     * there, so its errors are caught: a provider outage must never fail the order or payment action.
     */
    private static function dispatchAfterCommit(string $logId): void
    {
        DB::afterCommit(function () use ($logId) {
            try {
                SendNotificationJob::dispatch($logId);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @return array{0: string, 1: string} [title, message text] — kept short enough for 2 SMS segments
     */
    private function compose(Order $order, string $trigger, array $context): array
    {
        $eventModel = $order->event;
        $event = $eventModel?->title ?? $order->contextName();
        $money = fn (int $minor) => Money::formatMinor($minor, $order->currency);
        $total = $money((int) $order->total_minor);
        $code = $order->ticket_code;
        $number = $order->order_number;
        // U.S. formatting in the event's own time zone, e.g. "Saturday, November 21, 2026, 6:00 PM – 11:00 PM EST"
        $when = trim(implode(', ', array_filter([ReceiptService::eventDate($eventModel), ReceiptService::eventTime($eventModel)])));
        $where = ReceiptService::venue($eventModel);
        $method = PaymentStatusPresenter::methodLabel($order->method);
        // "{name}" in a host thank-you becomes the customer's first name.
        if ($trigger === 'host_appreciation' && filled($context['body'] ?? null)) {
            $firstName = trim((string) Str::before((string) $order->customer_name, ' '));
            if ($firstName !== '') {
                $context['body'] = str_replace(['{name}', '{first_name}', '{customer}'], $firstName, (string) $context['body']);
            }
        }
        // A $0 registration has nothing to pay, so it is described as a confirmed registration, not a payment.
        $isFreeRegistration = $order->method === 'free';

        return match ($trigger) {
            'restaurant_order_received' => [
                'Order received',
                "EventBite: we received your order {$number} from {$event} ({$total}). "
                    .(in_array($order->status, ['paid', 'partially_refunded'], true)
                        ? 'Payment is confirmed; the restaurant will start preparing it.'
                        : "Payment by {$method} is not confirmed yet; the order starts once it is.")
                    .($order->food_fulfillment_method === 'preorder' && $order->preorder_for
                        ? ' Ready by '.Carbon::parse($order->preorder_for)->format('D M j, g:i A').'.'
                        : ($order->food_fulfillment_method === 'delivery' ? ' It will be delivered to you.' : ' It will be ready for pickup.'))
                    .($context['tracking_url'] ?? null ? ' Track it here: '.$context['tracking_url'] : ''),
            ],
            'order_received' => $isFreeRegistration ? [
                'Registration confirmed',
                "EventBite: you're registered for {$event} (order {$number}). No payment needed; your ticket {$code} is ready in My tickets.",
            ] : [
                'Order received',
                "EventBite: we received order {$number} for {$event} ({$total}). "
                    .(in_array($order->status, ['paid', 'partially_refunded'], true)
                        ? "Payment is confirmed; your ticket is {$code}."
                        : "Payment by {$method} is not confirmed yet. Your ticket {$code} becomes valid once it is."),
            ],
            'guest_order_confirmation' => [
                $isFreeRegistration ? 'Registration confirmed — your ticket is here' : 'Order received — track it here',
                ($isFreeRegistration
                    ? "EventBite: you're registered for {$event} (order {$number}). No payment needed. "
                    : "EventBite: we received your guest order {$number} for {$event} ({$total}). ")
                    .'No account needed — track your order and tickets here: '.($context['tracking_url'] ?? 'your EventBite order page').'.'
                    .($isFreeRegistration ? " Your ticket is {$code}." : (in_array($order->status, ['paid', 'partially_refunded'], true)
                        ? " Payment is confirmed; your ticket is {$code}."
                        : " Payment by {$method} is not confirmed yet. Your ticket {$code} becomes valid once it is.")),
            ],
            'payment_awaiting_verification' => [
                'Payment awaiting verification',
                "EventBite: thanks, we have your {$method} reference for order {$number}. The organizer will check it; "
                    ."your ticket {$code} is not valid until they confirm the payment.",
            ],
            'payment_verified' => [
                'Payment confirmed',
                'EventBite: payment of '.$money((int) $order->amount_paid_minor)." ({$method}) for order {$number} is confirmed.",
            ],
            'payment_rejected' => [
                'Payment failed',
                "EventBite: the payment for order {$number} could not be verified"
                    .($order->rejection_reason ? " ({$order->rejection_reason})" : '')
                    .'. Your ticket is not valid. Please contact the organizer or pay again.',
            ],
            'cash_receipt_recorded' => [
                'Cash payment received',
                'EventBite: cash payment of '.Money::format($context['amount'] ?? 0, $order->currency)
                    ." recorded for order {$number}".(isset($context['receipt']) ? " (receipt {$context['receipt']})" : '')
                    .($order->balanceMinor() > 0 ? '. Balance due: '.$money($order->balanceMinor()).'.' : '. Paid in full.'),
            ],
            'ticket_issued' => [
                'Your ticket is ready',
                "EventBite: your ticket {$code} for {$event} is ready".($when !== '' ? " ({$when})" : '')
                    .'. Open it from My tickets to show the QR code at the entrance.',
            ],
            'event_updated' => [
                'Event details changed',
                "EventBite: {$event} has changed. It is now".($when !== '' ? " on {$when}" : '')
                    .($where ? " at {$where}" : '').". Your order {$number} and ticket {$code} still apply.",
            ],
            'event_reminders' => [
                'Event reminder',
                "EventBite: reminder, {$event} is ".($when !== '' ? "on {$when}" : 'coming up')
                    .($where ? " at {$where}" : '').". Your ticket: {$code}.",
            ],
            'refund_requested' => [
                'Refund request received',
                "EventBite: we received your refund request for order {$number}"
                    .(isset($context['reference']) ? " (case {$context['reference']})" : '')
                    .'. The organizer will review it; no money has been returned yet.',
            ],
            'refund_completed' => [
                'Refund issued',
                'EventBite: a refund of '.Money::format($context['amount'] ?? 0, $order->currency)
                    ." on order {$number} has been recorded".($order->status === 'refunded' ? ' and the ticket cancelled' : '')
                    .'. How long it takes to reach you depends on how you paid.',
            ],
            'pickup_instructions' => [
                'Food ready for pickup',
                "EventBite: your food for order {$number} is ready! Show order code {$code} at {$event}."
                    .(($eventModel?->pickup_instructions ?? $order->restaurantProfile?->pickup_instructions)
                        ? ' '.($eventModel?->pickup_instructions ?? $order->restaurantProfile?->pickup_instructions) : ''),
            ],
            'order_collection_completed' => [
                'Order collected',
                "EventBite: all items for ticket {$code} have been handed over. Enjoy {$event}!",
            ],
            'ticket_reissued' => [
                'Ticket QR replaced',
                "EventBite: the QR code for ticket {$code} ({$event}) was replaced for security. "
                    .'Any old screenshots or copies no longer work. Open My tickets for the new QR.',
            ],
            'order_status_update' => [
                match ((string) ($context['stage'] ?? '')) {
                    'confirmed' => 'Order confirmed',
                    'preparing' => 'Order being prepared',
                    'ready' => 'Order ready',
                    'picked_up' => 'Order picked up',
                    default => 'Order update',
                },
                "EventBite: order {$number} for {$event} is ".match ((string) ($context['stage'] ?? '')) {
                    'confirmed' => 'confirmed and being prepared for pickup',
                    'preparing' => 'being prepared now',
                    'ready' => 'ready for pickup',
                    'picked_up' => 'picked up — enjoy the event!',
                    default => 'updated',
                }.'. Show ticket '.$code.' at pickup.',
            ],
            'host_announcement' => [
                'Update from the organizer',
                "EventBite: {$event} — ".($context['title'] ?? 'Update from the organizer')
                    .(filled($context['body'] ?? null) ? ' — '.mb_strimwidth((string) $context['body'], 0, 300, '…') : '')
                    .'.',
            ],
            'host_appreciation' => [
                'A thank-you from the host',
                "EventBite: {$event} — ".($context['sender'] ?? 'The host').' says thank you'
                    .(filled($context['body'] ?? null) ? ': '.mb_strimwidth((string) $context['body'], 0, 300, '…') : '')
                    .'.',
            ],
            'checkout_reminder' => [
                'Your tickets are waiting',
                "EventBite: your order {$number} for {$event} ({$total}) is still waiting for payment. "
                    ."Tickets are not held forever — complete payment by {$method} to secure ticket {$code}. "
                    .'Guests: use the tracking link from your confirmation email.',
            ],
            'gate_admitted' => [
                'Ticket scanned at the gate',
                "EventBite: ticket {$code} for {$event} was just admitted"
                    .(filled($context['gate'] ?? null) ? ' at '.$context['gate'] : '')
                    .'. Enjoy! Not you? Contact the organizer right away.',
            ],
            'resale_listed' => [
                'Ticket listed for resale',
                "EventBite: a ticket from order {$number} ({$event}) is listed for official resale at face value ("
                    .Money::formatMinor((int) ($context['face_value_minor'] ?? 0), $order->currency)
                    .'). It cannot be used while listed. You can cancel the listing from My tickets until it sells.',
            ],
            'post_event_survey' => [
                'How was '.$event.'?',
                "EventBite: thanks for coming to {$event}! How likely are you to recommend it to a friend? "
                    .'It takes 10 seconds: '.($context['url'] ?? ''),
            ],
            'reengagement_offer' => [
                'A thank-you code for next time',
                'EventBite: thanks for your feedback on '.$event.'. Use code '.($context['code'] ?? '').' for '
                    .($context['percent'] ?? '').'% off tickets'.(! empty($context['next_event']) ? ' to '.$context['next_event'] : '').'. One use only.',
            ],
            'resale_sold' => [
                'Resale ticket sold',
                "EventBite: your resale ticket for {$event} (order {$number}) sold to the next fan on the waitlist. "
                    .'A face-value refund of '.Money::formatMinor((int) ($context['face_value_minor'] ?? 0), $order->currency)
                    .' has been requested from the organizer.',
            ],
            'ticket_revoked' => [
                'Ticket QR deactivated',
                "EventBite: ticket {$code} for {$event} has been deactivated"
                    .(isset($context['reason']) && $context['reason'] !== '' ? " ({$context['reason']})" : '')
                    .'. If you believe this is a mistake, contact the event organizer.',
            ],
        };
    }
}
