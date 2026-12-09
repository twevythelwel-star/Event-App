<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Jobs\DeliverOrganizerWebhook;
use App\Models\Order;
use App\Models\OrganizerWebhook;
use App\Models\OrganizerWebhookDelivery;
use App\Models\User;
use App\Support\OutboundUrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Outbound webhooks: an organizer registers an https endpoint and the events it wants; each event becomes a
 * delivery row and a queued, retried, HMAC-signed POST (see DeliverOrganizerWebhook).
 *
 * Signature: X-EventBite-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>" with the secret>.
 */
final class OrganizerWebhookService
{
    /** @var array<string, string> event type => what it means (shown in Settings) */
    public const EVENTS = [
        'order.paid' => 'An order is paid',
        'order.refunded' => 'An order is refunded',
        'order.cancelled' => 'An order is cancelled or expires',
        'order.ready_for_pickup' => 'A food order is ready for pickup',
        'ticket.checked_in' => 'A ticket is scanned in at the gate',
    ];

    public const MAX_WEBHOOKS = 5;

    /** Consecutive failed deliveries after which an endpoint is switched off. */
    public const DISABLE_AFTER_FAILURES = 15;

    /**
     * @param  list<string>  $events
     * @return array{webhook: OrganizerWebhook, secret: string} the secret is shown to the owner once
     */
    public function register(string $organizerId, User $creator, string $url, array $events): array
    {
        OutboundUrlGuard::check($url);
        $events = array_values(array_intersect(array_keys(self::EVENTS), $events));
        if ($events === []) {
            throw new InvalidArgumentException('Choose at least one event to send.');
        }
        if (OrganizerWebhook::where('organizer_id', $organizerId)->count() >= self::MAX_WEBHOOKS) {
            throw new InvalidArgumentException('An organizer can have at most '.self::MAX_WEBHOOKS.' webhook endpoints.');
        }
        $secret = 'whsec_'.Str::random(40);
        $webhook = OrganizerWebhook::create([
            'organizer_id' => $organizerId,
            'created_by' => $creator->id,
            'url' => trim($url),
            'secret' => $secret,
            'events' => $events,
            'is_active' => true,
        ]);

        return ['webhook' => $webhook, 'secret' => $secret];
    }

    /**
     * Queue an event for every active endpoint of the organizer that asked for it.
     *
     * @param  array<string, mixed>  $data
     * @return int deliveries queued
     */
    public function dispatch(string $organizerId, string $eventType, array $data): int
    {
        $webhooks = OrganizerWebhook::where('organizer_id', $organizerId)->where('is_active', true)->get()
            ->filter(fn (OrganizerWebhook $webhook) => $webhook->wants($eventType) || $eventType === 'ping');

        foreach ($webhooks as $webhook) {
            $this->queue($webhook, $eventType, $data);
        }

        return $webhooks->count();
    }

    /** Send a test event to one endpoint, whatever it subscribes to. */
    public function ping(OrganizerWebhook $webhook): OrganizerWebhookDelivery
    {
        return $this->queue($webhook, 'ping', ['message' => 'Test event from EventBite. Your endpoint is reachable.']);
    }

    /** @param  array<string, mixed>  $data */
    private function queue(OrganizerWebhook $webhook, string $eventType, array $data): OrganizerWebhookDelivery
    {
        $delivery = OrganizerWebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'event_type' => $eventType,
            'payload' => [],
            'status' => OrganizerWebhookDelivery::PENDING,
        ]);
        // The delivery id doubles as the event id receivers dedupe on.
        $delivery->forceFill(['payload' => [
            'id' => $delivery->id,
            'type' => $eventType,
            'created_at' => now()->toIso8601String(),
            'data' => $data,
        ]])->save();

        DB::afterCommit(fn () => DeliverOrganizerWebhook::dispatch($delivery->id));

        return $delivery;
    }

    /** @return array<string, string> headers that sign one body */
    public static function signatureHeaders(string $secret, string $body, int $timestamp): array
    {
        return ['X-EventBite-Signature' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret)];
    }

    /**
     * The order as webhook receivers see it (amounts in minor units).
     *
     * @return array<string, mixed>
     */
    public static function orderData(Order $order): array
    {
        return [
            'order_id' => (string) $order->id,
            'order_number' => (string) $order->order_number,
            'event_id' => (string) $order->event_id,
            'status' => (string) $order->status,
            'fulfillment_status' => $order->fulfillment_status,
            'customer_name' => (string) $order->customer_name,
            'email' => $order->email,
            'currency' => (string) $order->currency,
            'total_minor' => (int) $order->total_minor,
            'amount_paid_minor' => (int) $order->amount_paid_minor,
            'refunded_minor' => (int) $order->refunded_minor,
            'placed_at' => $order->created_at?->toIso8601String(),
        ];
    }
}
