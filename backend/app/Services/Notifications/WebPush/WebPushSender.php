<?php

declare(strict_types=1);

namespace App\Services\Notifications\WebPush;

use App\Http\Requests\StorePushSubscriptionRequest;
use App\Models\PushSubscription;
use App\Services\Notifications\NotificationNotSent;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Delivers one lock-screen notification to every browser a user subscribed. A subscription the push service
 * reports as gone (404/410) is deleted; any other failure is retried by the notification job.
 */
class WebPushSender
{
    public static function configured(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    /**
     * @param  array{title: string, body: string, url?: ?string, tag?: ?string}  $message
     * @return string a short delivery summary for the notification log
     *
     * @throws NotificationNotSent when push is off or the user has no subscribed browser (not worth retrying)
     * @throws RuntimeException when every browser failed for a reason that may pass
     */
    public function sendToUser(int $userId, array $message, string $urgency = 'normal'): string
    {
        if (! self::configured()) {
            throw new NotificationNotSent('Web Push is not configured (VAPID keys are not set).');
        }
        $subscriptions = PushSubscription::where('user_id', $userId)->get();
        if ($subscriptions->isEmpty()) {
            throw new NotificationNotSent('The customer has not enabled lock-screen notifications on any device.');
        }

        $payload = (string) json_encode([
            'title' => mb_substr($message['title'], 0, 120),
            'body' => mb_substr($message['body'], 0, 600),
            'url' => $message['url'] ?? '/',
            'tag' => $message['tag'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $delivered = 0;
        $gone = 0;
        $errors = [];
        foreach ($subscriptions as $subscription) {
            if (! StorePushSubscriptionRequest::isAllowedPushEndpoint($subscription->endpoint)) {
                $subscription->delete();
                $gone++;

                continue;
            }
            try {
                $response = Http::timeout(10)
                    ->withHeaders([
                        'Authorization' => WebPushCrypto::vapidAuthorization(
                            $subscription->endpoint,
                            (string) config('services.webpush.subject'),
                            (string) config('services.webpush.public_key'),
                            (string) config('services.webpush.private_key'),
                        ),
                        'Content-Encoding' => 'aes128gcm',
                        'TTL' => '3600',
                        'Urgency' => in_array($urgency, ['very-low', 'low', 'normal', 'high'], true) ? $urgency : 'normal',
                    ])
                    ->withBody(WebPushCrypto::encrypt($payload, $subscription->public_key, $subscription->auth_token), 'application/octet-stream')
                    ->post($subscription->endpoint);
            } catch (\InvalidArgumentException $e) {
                // A malformed subscription can never work: drop it.
                $subscription->delete();
                $gone++;

                continue;
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();

                continue;
            }

            if ($response->successful()) {
                $subscription->forceFill(['last_sent_at' => now()])->save();
                $delivered++;
            } elseif (in_array($response->status(), [404, 410], true)) {
                $subscription->delete();
                $gone++;
            } else {
                $errors[] = 'HTTP '.$response->status();
            }
        }

        if ($delivered > 0) {
            return "webpush:{$delivered}/".$subscriptions->count();
        }
        if ($errors === []) {
            throw new NotificationNotSent("Every subscribed browser had unsubscribed ({$gone} removed).");
        }

        throw new RuntimeException('Web Push delivery failed: '.implode('; ', array_slice($errors, 0, 3)));
    }
}
