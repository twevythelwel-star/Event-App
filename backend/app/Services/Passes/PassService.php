<?php

declare(strict_types=1);

namespace App\Services\Passes;

use App\Models\Event;
use App\Models\EventPassProduct;
use App\Models\PassPurchase;
use App\Models\PassRedemption;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Membership / season / multi-event passes.
 *
 * A pass is an organizer-scoped credential: it admits its holder once per
 * covered event (same organizer, event date inside the product's validity
 * window). Admission goes through the same locked, audited path as ticket
 * scans — a pass is a credential, not a payment authorization.
 */
class PassService
{
    public const TOKEN_PREFIX = 'pass_';

    /** Issue a pass to a registered user. Returns the purchase with the raw token for QR display. */
    public function issue(EventPassProduct $product, User $holder, ?User $issuer = null, ?string $orderId = null): PassPurchase
    {
        $token = self::TOKEN_PREFIX.Str::lower(Str::random(48));

        return PassPurchase::create([
            'product_id' => $product->id,
            'organizer_id' => $product->organizer_id,
            'user_id' => $holder->id,
            'order_id' => $orderId,
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'status' => 'active',
            'issued_by' => $issuer?->id,
        ]);
    }

    /**
     * Gate admission for a scanned pass token. Mirrors TicketVerificationService's
     * contract so scanners treat passes and tickets uniformly.
     *
     * @return array{success: bool, valid: bool, already_admitted: bool, rejection_reason: ?string, ticket: array, pass?: bool}
     */
    public function verifyGate(string $token, Event $event, User $verifier, bool $manual = false, ?string $requestId = null): array
    {
        return DB::transaction(function () use ($token, $event, $verifier, $manual, $requestId) {
            $purchase = PassPurchase::where('token_hash', hash('sha256', trim($token)))->lockForUpdate()->first();

            $reject = function (string $reason) use ($event, $verifier, $manual) {
                AuditLogService::log(
                    action: 'pass_redemption_rejected',
                    targetEntity: 'events',
                    targetId: (string) $event->id,
                    details: 'Pass scan rejected at gate by '.$verifier->email.'. Reason: '.$reason.($manual ? ' (manual).' : ''),
                    actor: $verifier,
                    organizerId: (string) $event->organizer_id,
                    eventId: (string) $event->id
                );

                return ['success' => false, 'valid' => false, 'already_admitted' => false,
                    'rejection_reason' => $reason, 'ticket' => [], 'pass' => true];
            };

            if (! $purchase) {
                return $reject('No pass matches that code.');
            }
            if (! $purchase->isActive()) {
                return $reject('This pass has been revoked by the organizer.');
            }

            $product = $purchase->product;
            if (! $product) {
                return $reject('This pass product no longer exists.');
            }
            if (! $product->coversEvent($event)) {
                $reason = (string) $event->organizer_id !== (string) $product->organizer_id
                    ? 'This pass is issued by a different organizer.'
                    : 'This event is outside the pass validity window.';

                return $reject($reason);
            }
            if ($product->max_redemptions !== null
                && $purchase->redemptions()->count() >= $product->max_redemptions) {
                return $reject('This pass has reached its maximum number of admissions.');
            }

            // Replay guard: same request id already admitted this pass at this event.
            if ($requestId !== null) {
                $existing = PassRedemption::where('pass_purchase_id', $purchase->id)
                    ->where('event_id', $event->id)->first();
                if ($existing) {
                    return ['success' => true, 'valid' => true, 'already_admitted' => false, 'replayed' => true,
                        'rejection_reason' => null, 'pass' => true,
                        'ticket' => $this->ticketData($purchase, $product, $event)];
                }
            }

            try {
                PassRedemption::create([
                    'pass_purchase_id' => $purchase->id,
                    'event_id' => $event->id,
                    'verified_by' => $verifier->id,
                    'checked_in_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return ['success' => false, 'valid' => false, 'already_admitted' => true,
                    'rejection_reason' => 'Duplicate admission prevented: this pass was already used at this event.',
                    'ticket' => [], 'pass' => true];
            }

            AuditLogService::log(
                action: 'pass_redemption_verified',
                targetEntity: 'pass_purchases',
                targetId: (string) $purchase->id,
                details: "Pass {$purchase->id} ({$product->name}) admitted holder {$purchase->user_id} at \"{$event->title}\" by {$verifier->email}."
                    .($manual ? ' (manual).' : ' (QR scan).'),
                actor: $verifier,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return ['success' => true, 'valid' => true, 'already_admitted' => false,
                'rejection_reason' => null, 'pass' => true,
                'ticket' => $this->ticketData($purchase, $product, $event)];
        });
    }

    /** Gate check by SHA-256 hash only (offline-sync reconciliation). */
    public function verifyGateByHash(string $tokenHash, Event $event, User $verifier, ?string $requestId = null): ?array
    {
        $hash = strtolower(trim($tokenHash));
        if (! preg_match('/^[a-f0-9]{64}$/', $hash)) {
            return null;
        }
        $purchase = PassPurchase::where('token_hash', $hash)->first();
        if (! $purchase) {
            return null;
        }

        // Re-run the same admission logic with the stored token.
        return $this->verifyGate($purchase->token, $event, $verifier, false, $requestId);
    }

    /** @return array<string, mixed> */
    private function ticketData(PassPurchase $purchase, EventPassProduct $product, Event $event): array
    {
        return [
            'pass' => true,
            'pass_name' => $product->name,
            'holder_name' => $purchase->holder?->name,
            'event_title' => $event->title,
            'valid_from' => $product->valid_from->toDateString(),
            'valid_until' => $product->valid_until->toDateString(),
        ];
    }

    public static function generateToken(): string
    {
        return self::TOKEN_PREFIX.Str::lower(Str::random(48));
    }
}
