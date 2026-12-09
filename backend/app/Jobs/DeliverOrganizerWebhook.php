<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OrganizerWebhookDelivery;
use App\Services\Integrations\OrganizerWebhookService;
use App\Support\OutboundUrlGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * POSTs one webhook delivery: JSON body, HMAC signature, 10 s timeout, no redirects, pinned to the address the
 * SSRF guard approved. A 2xx response is success; anything else is retried with backoff (the job releases itself;
 * it never throws, so a failing receiver can't break the request that raised the event). After too many failures
 * in a row the endpoint is switched off and the owner sees why in Settings.
 */
class DeliverOrganizerWebhook implements ShouldQueue
{
    use Queueable;

    /** Attempts are counted on the delivery row and the job re-queues itself, so the queue's own limit is high. */
    public const MAX_ATTEMPTS = 6;

    public int $tries = 10;

    /** @var list<int> seconds between attempts */
    public array $backoff = [30, 120, 600, 1800, 7200];

    public function __construct(public string $deliveryId) {}

    public function handle(): void
    {
        $delivery = OrganizerWebhookDelivery::with('webhook')->find($this->deliveryId);
        $webhook = $delivery?->webhook;
        if (! $delivery || ! $webhook || $delivery->status === OrganizerWebhookDelivery::DELIVERED) {
            return;
        }
        if (! $webhook->is_active) {
            $delivery->forceFill(['status' => OrganizerWebhookDelivery::FAILED, 'error' => 'Endpoint is switched off.'])->save();

            return;
        }

        $delivery->increment('attempts');
        try {
            $target = OutboundUrlGuard::check($webhook->url);
        } catch (InvalidArgumentException $e) {
            // The address now resolves somewhere it must not go: never retry that.
            $this->recordFailure($delivery, null, $e->getMessage(), final: true);

            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = now()->getTimestamp();
        try {
            $response = Http::timeout(10)->connectTimeout(5)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]],
                ])
                ->withHeaders(OrganizerWebhookService::signatureHeaders((string) $webhook->secret, $body, $timestamp) + [
                    'User-Agent' => 'EventBite-Webhooks/1.0',
                    'X-EventBite-Event' => $delivery->event_type,
                    'X-EventBite-Delivery' => $delivery->id,
                ])
                ->withBody($body, 'application/json')
                ->post($webhook->url);
        } catch (Throwable $e) {
            $this->retryLater($delivery, null, 'Could not connect: '.mb_substr($e->getMessage(), 0, 180));

            return;
        }

        if ($response->successful()) {
            $delivery->forceFill(['status' => OrganizerWebhookDelivery::DELIVERED, 'response_status' => $response->status(),
                'error' => null, 'delivered_at' => now()])->save();
            $webhook->forceFill(['consecutive_failures' => 0, 'last_delivered_at' => now()])->save();

            return;
        }

        $this->retryLater($delivery, $response->status(), 'Endpoint answered HTTP '.$response->status().'.');
    }

    /** Record the failure and put the job back on the queue with backoff, until the attempts run out. */
    private function retryLater(OrganizerWebhookDelivery $delivery, ?int $status, string $error): void
    {
        $this->recordFailure($delivery, $status, $error);
        if ($delivery->status === OrganizerWebhookDelivery::PENDING && $delivery->webhook->is_active) {
            // Never thrown: a failing receiver must not fail the request that raised the event.
            $this->release($this->backoff[$delivery->attempts - 1] ?? 7200);
        }
    }

    private function recordFailure(OrganizerWebhookDelivery $delivery, ?int $status, string $error, bool $final = false): void
    {
        $delivery->forceFill(['response_status' => $status, 'error' => $error,
            'status' => $final || $delivery->attempts >= self::MAX_ATTEMPTS ? OrganizerWebhookDelivery::FAILED : OrganizerWebhookDelivery::PENDING])->save();

        $webhook = $delivery->webhook;
        $webhook->increment('consecutive_failures');
        if ($webhook->consecutive_failures >= OrganizerWebhookService::DISABLE_AFTER_FAILURES) {
            $webhook->forceFill(['is_active' => false, 'disabled_at' => now()])->save();
        }
    }
}
