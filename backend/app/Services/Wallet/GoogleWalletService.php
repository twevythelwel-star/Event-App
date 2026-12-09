<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Event;
use App\Models\GoogleWalletPass;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Wallet "Save to Google Wallet" passes for tickets.
 *
 * Flow: we build a Generic pass object for the order, wrap it in the save-to-wallet JWT
 * (origJSON + RSA-SHA256 signature with the service account key, outer JWT RS256), and the
 * customer taps the link — Google validates and saves the pass. No card or identity data is
 * sent; the pass shows event details and a link back to the ticket.
 *
 * Configuration (config/services.php `google_wallet`): issuer id (the Wallet issuer ID from
 * Google Pay & Wallet Console) and a service account JSON (path or inline array with
 * client_email + private_key). Without both, passes are simply not offered.
 */
final class GoogleWalletService
{
    public function configured(): bool
    {
        return $this->issuerId() !== '' && $this->serviceAccount() !== null;
    }

    private function issuerId(): string
    {
        return trim((string) config('services.google_wallet.issuer_id', ''));
    }

    /** @return array{client_email: string, private_key: string}|null */
    private function serviceAccount(): ?array
    {
        $raw = config('services.google_wallet.service_account');
        if (is_string($raw) && $raw !== '') {
            // Either a path to a service-account JSON file, or the JSON itself.
            $path = str_starts_with($raw, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $raw)
                ? $raw
                : base_path($raw);
            if (is_file($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                $raw = is_array($decoded) ? $decoded : null;
            } else {
                $decoded = json_decode($raw, true);
                $raw = is_array($decoded) ? $decoded : null;
            }
        }
        if (! is_array($raw)) {
            return null;
        }
        $email = (string) ($raw['client_email'] ?? '');
        $key = (string) ($raw['private_key'] ?? '');

        return $email !== '' && $key !== '' ? ['client_email' => $email, 'private_key' => $key] : null;
    }

    /** Why this order can't be added to Google Wallet, or null when it can. */
    public function refusal(Order $order, User $user): ?string
    {
        if (! $this->configured()) {
            return 'Google Wallet passes aren’t available yet.';
        }
        if ($order->user_id !== null && (int) $order->user_id !== (int) $user->id) {
            return 'Only the ticket holder can add this ticket to Google Wallet.';
        }
        if (! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            return 'Your ticket can be added to Google Wallet once the payment is confirmed.';
        }
        if ($order->token_revoked_at !== null || in_array($order->status, ['refunded', 'cancelled', 'rejected', 'expired'], true)) {
            return 'This ticket isn’t valid for entry, so it can’t be added to Google Wallet.';
        }

        return null;
    }

    /**
     * The "Save to Google Wallet" URL for this order's pass. Creates (or reuses) the
     * google_wallet_passes row so the object id is stable across devices.
     */
    public function saveUrlFor(Order $order, User $user): string
    {
        $pass = $this->passFor($order, $user);
        $object = $this->objectPayload($order, $pass);
        $jwt = $this->saveJwt($object);

        return 'https://pay.google.com/gp/v/save/'.$jwt;
    }

    public function passFor(Order $order, User $user): GoogleWalletPass
    {
        return GoogleWalletPass::where('order_id', $order->id)->where('user_id', $user->id)
            ->where('status', GoogleWalletPass::ACTIVE)->first()
            ?? GoogleWalletPass::create([
                'order_id' => $order->id,
                'user_id' => $user->id,
                'class_id' => $this->classId(),
                'object_id' => $this->objectIdFor($order),
                'status' => GoogleWalletPass::ACTIVE,
            ]);
    }

    public function classId(): string
    {
        return $this->issuerId().'.eventbite_ticket';
    }

    public function objectIdFor(Order $order): string
    {
        return $this->issuerId().'.order_'.str_replace('-', '', (string) $order->id);
    }

    /** The Generic pass object JSON (what origJSON wraps). */
    public function objectPayload(Order $order, GoogleWalletPass $pass): array
    {
        $order->loadMissing(['items', 'event' => fn ($q) => $q->withoutGlobalScopes()]);
        $event = $order->event;
        $ticketSummary = $order->items
            ->map(fn ($item) => max(1, (int) $item->quantity).' × '.$item->name)
            ->take(3)->implode(', ');

        return array_filter([
            'id' => $pass->object_id,
            'classId' => $pass->class_id,
            'genericType' => 'GENERIC_TYPE_UNSPECIFIED',
            'state' => 'ACTIVE',
            'cardTitle' => ['defaultValue' => ['language' => 'en-US', 'value' => (string) ($event->title ?? 'EventBite ticket')]],
            'subheader' => ['defaultValue' => ['language' => 'en-US', 'value' => 'EventBite admission']],
            'header' => ['defaultValue' => ['language' => 'en-US', 'value' => (string) $order->ticket_code]],
            'hexBackgroundColor' => '#1e1b4b',
            'logo' => ['sourceUri' => ['uri' => rtrim((string) config('app.url'), '/').'/images/brand/logo-mark.svg']],
            'linksModuleData' => [
                'uris' => [[
                    'uri' => rtrim((string) config('app.url'), '/').'/tickets/'.$order->id,
                    'description' => 'View your ticket',
                ]],
            ],
            'textModulesData' => array_values(array_filter([
                ['header' => 'Order', 'body' => (string) $order->order_number],
                ['header' => 'Tickets', 'body' => $ticketSummary !== '' ? $ticketSummary : 'Admission pass'],
                ['header' => 'Holder', 'body' => (string) $order->customer_name],
            ])),
            'datetimeModules' => $this->datetimeModules($order, $event),
        ], fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /** @return list<array>|null */
    private function datetimeModules(Order $order, ?Event $event): ?array
    {
        $start = $event->starts_at ?? ($event?->event_date_iso ? Carbon::parse((string) $event->event_date_iso) : null);
        if (! $start) {
            return null;
        }

        return [[
            'header' => 'Event',
            'body' => $start->copy()->setTimezone($event->timezone ?: config('app.timezone'))->format('M j, Y g:i A'),
        ]];
    }

    /**
     * The save-to-wallet JWT: outer RS256 JWT whose payload carries origJSON (the pass
     * object as a JSON string) and signature (RSA-SHA256 of origJSON with the service
     * account private key, base64) — the format Google Wallet validates.
     */
    public function saveJwt(array $object): string
    {
        $account = $this->serviceAccount();
        if ($account === null) {
            throw new \RuntimeException('Google Wallet is not configured.');
        }

        $origJson = json_encode($object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = '';
        if (! openssl_sign($origJson, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the Google Wallet pass.');
        }

        $payload = [
            'origJSON' => $origJson,
            'signature' => base64_encode($signature),
            'iss' => $account['client_email'],
            'aud' => 'google',
            'typ' => 'savetowallet',
            'origins' => [rtrim((string) config('app.url'), '/')],
        ];

        return $this->jwt(['alg' => 'RS256', 'typ' => 'JWT'], $payload, $account['private_key']);
    }

    /** RS256 JWT sign (no external JWT library needed). */
    private function jwt(array $header, array $payload, string $privateKey): string
    {
        $b64 = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $segments = $b64(json_encode($header)).'.'.$b64(json_encode($payload));
        $signature = '';
        if (! openssl_sign($segments, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the Google Wallet JWT.');
        }

        return $segments.'.'.$b64($signature);
    }

    /**
     * Push an updated pass object to Google when the order changed (void on refund,
     * refresh details). Best-effort: failures are logged, never thrown into the caller.
     */
    public function syncOrder(Order $order): void
    {
        if (! $this->configured()) {
            return;
        }
        try {
            $passes = GoogleWalletPass::where('order_id', $order->id)->where('status', GoogleWalletPass::ACTIVE)->get();
            if ($passes->isEmpty()) {
                return;
            }
            $order->loadMissing(['items', 'event' => fn ($q) => $q->withoutGlobalScopes()]);
            $token = $this->accessToken();
            foreach ($passes as $pass) {
                $voided = in_array($order->status, ['refunded', 'cancelled', 'rejected', 'expired'], true)
                    || $order->token_revoked_at !== null;
                $object = $this->objectPayload($order, $pass);
                if ($voided) {
                    $object['state'] = 'EXPIRED';
                }
                $response = Http::withToken($token)->acceptJson()->timeout(15)
                    ->patch('https://walletobjects.googleapis.com/walletobjects/v1/'.$pass->object_id, $object);
                if ($response->successful()) {
                    $pass->forceFill(['last_synced_at' => now(),
                        'status' => $voided ? GoogleWalletPass::VOIDED : GoogleWalletPass::ACTIVE])->save();
                } else {
                    Log::warning('google_wallet.sync_failed', ['object_id' => $pass->object_id, 'status' => $response->status()]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('google_wallet.sync_error', ['order_id' => $order->id, 'exception' => $e::class]);
        }
    }

    /** OAuth2 access token for the Wallet API, from the service account (JWT bearer grant). */
    private function accessToken(): string
    {
        $account = $this->serviceAccount();
        if ($account === null) {
            throw new \RuntimeException('Google Wallet is not configured.');
        }
        $now = time();
        $claims = [
            'iss' => $account['client_email'],
            'scope' => 'https://www.googleapis.com/auth/wallet_object.issuer',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ];
        $jwt = $this->jwt(['alg' => 'RS256', 'typ' => 'JWT'], $claims, $account['private_key']);

        $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        $token = (string) data_get($response->json(), 'access_token', '');
        if (! $response->successful() || $token === '') {
            throw new \RuntimeException('Google Wallet token exchange failed.');
        }

        return $token;
    }

    /** Record issuance for analytics/audit (called when a pass URL is handed out). */
    public function recordIssued(GoogleWalletPass $pass, Order $order): void
    {
        AuditLogService::log(
            action: 'google_wallet_pass_issued',
            targetEntity: 'orders',
            targetId: (string) $order->id,
            details: 'Google Wallet pass '.$pass->object_id.' made available for order '.$order->order_number,
            organizerId: (string) $order->organizer_id,
            eventId: $order->event_id ? (string) $order->event_id : null,
        );
    }
}
