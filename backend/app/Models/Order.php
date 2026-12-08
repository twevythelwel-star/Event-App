<?php

declare(strict_types=1);

namespace App\Models;

use App\Events\OrderStatusUpdated;
use App\Models\Concerns\SyncsMinorUnits;
use App\Services\AuditLogService;
use App\Services\Notifications\NotificationService;
use App\Services\OrderPlacementException;
use App\Support\Currency;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes, SyncsMinorUnits;

    protected $fillable = [
        'organizer_id',
        'event_id',
        'user_id',
        'is_guest_order',
        'guest_email',
        'guest_name',
        'guest_phone',
        'guest_token_hash',
        'guest_token_expires_at',
        'ticket_code',
        'order_number',
        'customer_name',
        'customer_phone',
        'email',
        'method',
        'subtotal',
        'packaging_fee',
        'total_amount',
        'amount_paid',
        'subtotal_minor',
        'discount_minor',
        'fees_minor',
        'tax_minor',
        'total_minor',
        'amount_paid_minor',
        'refunded_minor',
        'currency',
        'status',
        'fulfillment_status',
        'payment_reference',
        'sender_name',
        'verified_at',
        'verified_by',
        'verification_notes',
        'rejection_reason',
        'refund_details',
        'authorized_unpaid',
        'secure_ticket_token',
        'secure_ticket_token_hash',
        'encrypted_qr_payload',
        'token_version',
        'token_reissued_at',
        'token_revoked_at',
        'revocation_reason',
        'idempotency_key',
        'ticket_restrictions',
        'all_handed_over',
        'closed_at',
        'reservation_expires_at',
        'inventory_released_at',
        'affiliate_id',
        'discount_code_id',
        'is_complimentary',
        'issued_by',
        'complimentary_reason',
        'check_in_request_id',
        'notes',
        'food_fulfillment_method',
        'pickup_window',
        'pickup_window_id',
        'delivery_location',
        'dietary_requirements',
        'registration_answers',
        'waiver_accepted_at',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'referrer_host',
        'hold_reminder_sent_at',
    ];

    protected $hidden = [
        'secure_ticket_token',
        'secure_ticket_token_hash',
        'encrypted_qr_payload',
        'guest_token_hash',
    ];

    /**
     * In-memory ephemeral vault mapping SHA-256 token hashes to raw tokens for QR generation/delivery.
     * Raw tokens are NEVER stored in the SQL database; the database stores only SHA-256 hashes.
     *
     * @var array<string, string>
     */
    private static array $runtimeTokenVault = [];

    /**
     * Transient raw token on the current model instance for immediate QR delivery.
     */
    protected ?string $rawTicketToken = null;

    protected $casts = [
        'subtotal' => 'decimal:2',
        'packaging_fee' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'subtotal_minor' => 'integer',
        'discount_minor' => 'integer',
        'fees_minor' => 'integer',
        'tax_minor' => 'integer',
        'total_minor' => 'integer',
        'amount_paid_minor' => 'integer',
        'refunded_minor' => 'integer',
        'refund_details' => 'array',
        'ticket_restrictions' => 'array',
        'authorized_unpaid' => 'boolean',
        'all_handed_over' => 'boolean',
        'verified_at' => 'datetime',
        'closed_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'reservation_expires_at' => 'datetime',
        'inventory_released_at' => 'datetime',
        'is_complimentary' => 'boolean',
        'is_guest_order' => 'boolean',
        'guest_token_expires_at' => 'datetime',
        'dietary_requirements' => 'array',
        'registration_answers' => 'array',
        'waiver_accepted_at' => 'datetime',
        'hold_reminder_sent_at' => 'datetime',
        'token_version' => 'integer',
        'token_reissued_at' => 'datetime',
        'token_revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $order): void {
            // Ensure the SQL database never stores a plaintext tok_... token:
            // secure_ticket_token_hash holds the SHA-256 hash and encrypted_qr_payload holds AEAD ciphertext.
            $rawAttr = isset($order->attributes['secure_ticket_token']) ? trim((string) $order->attributes['secure_ticket_token']) : '';
            if ($rawAttr !== '' && ! str_starts_with($rawAttr, 'sha256:')) {
                if (preg_match('/^[a-f0-9]{64}$/i', $rawAttr) === 1 && ! str_starts_with($rawAttr, 'tok_')) {
                    $hash = strtolower($rawAttr);
                } else {
                    $hash = self::hashTicketToken($rawAttr);
                    self::rememberRawToken($hash, $rawAttr);
                    $order->rawTicketToken = $rawAttr;
                    if ($order->token_revoked_at === null) {
                        $order->attributes['encrypted_qr_payload'] = self::encryptQrPayload($hash, $rawAttr);
                    }
                }
                $order->attributes['secure_ticket_token'] = 'sha256:'.$hash;
                if ($order->token_revoked_at === null) {
                    $order->attributes['secure_ticket_token_hash'] = $hash;
                }
            } elseif (str_starts_with($rawAttr, 'sha256:') && empty($order->attributes['secure_ticket_token_hash']) && $order->token_revoked_at === null) {
                $order->attributes['secure_ticket_token_hash'] = strtolower(substr($rawAttr, 7));
            }

            if ($order->token_revoked_at !== null) {
                $order->attributes['encrypted_qr_payload'] = null;
            }
        });

        // Append-only status trail + the OrderStatusUpdated event customers poll/broadcast on.
        static::created(function (self $order): void {
            self::recordStatusHistory($order, 'Order placed.');
            try {
                event(new OrderStatusUpdated($order));
            } catch (\Throwable) {
            }
        });
        static::updated(function (self $order): void {
            if (! $order->wasChanged('status') && ! $order->wasChanged('fulfillment_status')) {
                return;
            }
            $changes = [];
            if ($order->wasChanged('status')) {
                $changes[] = 'payment '.($order->getOriginal('status') ?: 'new').' → '.$order->status;
            }
            if ($order->wasChanged('fulfillment_status')) {
                $changes[] = 'fulfillment '.($order->getOriginal('fulfillment_status') ?: 'new').' → '.$order->fulfillment_status;
            }
            self::recordStatusHistory($order, implode('; ', $changes).'.');
            try {
                event(new OrderStatusUpdated($order->fresh() ?? $order));
            } catch (\Throwable) {
                // Status history is already written; a listener failure must not break the save.
            }
        });
    }

    /**
     * Append one row to the order's status history. Never throws into the caller's transaction:
     * history is best-effort alongside the state change itself.
     */
    private static function recordStatusHistory(self $order, string $note): void
    {
        try {
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => (string) $order->status,
                'fulfillment_status' => $order->fulfillment_status,
                'note' => mb_substr($note, 0, 255),
                'changed_by' => function_exists('auth') ? optional(auth()->user())->id : null,
            ]);
        } catch (\Throwable $e) {
            if (function_exists('report')) {
                report($e);
            }
        }
    }

    /**
     * Mutator: when a raw token is assigned, remember it in memory, encrypt it into encrypted_qr_payload
     * for multi-replica QR delivery, and store ONLY its SHA-256 hash in secure_ticket_token(_hash).
     */
    public function setSecureTicketTokenAttribute(?string $value): void
    {
        $clean = trim((string) $value);
        if ($clean === '') {
            $this->attributes['secure_ticket_token'] = '';
            $this->attributes['encrypted_qr_payload'] = null;
            $this->rawTicketToken = null;

            return;
        }

        if (str_starts_with($clean, 'sha256:')) {
            $hash = strtolower(substr($clean, 7));
            $this->attributes['secure_ticket_token'] = 'sha256:'.$hash;
            if (($this->attributes['token_revoked_at'] ?? null) === null) {
                $this->attributes['secure_ticket_token_hash'] = $hash;
            }

            return;
        }

        if (preg_match('/^[a-f0-9]{64}$/i', $clean) === 1 && ! str_starts_with($clean, 'tok_')) {
            $hash = strtolower($clean);
            $this->attributes['secure_ticket_token'] = 'sha256:'.$hash;
            if (($this->attributes['token_revoked_at'] ?? null) === null) {
                $this->attributes['secure_ticket_token_hash'] = $hash;
            }

            return;
        }

        $hash = self::hashTicketToken($clean);
        self::rememberRawToken($hash, $clean);
        $this->rawTicketToken = $clean;
        $this->attributes['secure_ticket_token'] = 'sha256:'.$hash;
        if (($this->attributes['token_revoked_at'] ?? null) === null) {
            $this->attributes['secure_ticket_token_hash'] = $hash;
            $this->attributes['encrypted_qr_payload'] = self::encryptQrPayload($hash, $clean);
        }
    }

    /**
     * Accessor: returns the raw token for QR generation/delivery across any container replica
     * by decrypting encrypted_qr_payload (bound to secure_ticket_token_hash).
     */
    public function getSecureTicketTokenAttribute(?string $value): ?string
    {
        $hash = $this->attributes['secure_ticket_token_hash'] ?? null;
        if (! $hash && is_string($value) && str_starts_with($value, 'sha256:')) {
            $hash = strtolower(substr($value, 7));
        }

        if ($this->rawTicketToken !== null && (! $hash || self::hashTicketToken($this->rawTicketToken) === $hash)) {
            return $this->rawTicketToken;
        }

        if (is_string($hash) && $hash !== '') {
            $recalled = self::recallRawToken($hash);
            if ($recalled !== null) {
                return $this->rawTicketToken = $recalled;
            }

            $decrypted = self::decryptQrPayload($this->attributes['encrypted_qr_payload'] ?? null, $hash);
            if ($decrypted !== null) {
                self::rememberRawToken($hash, $decrypted);

                return $this->rawTicketToken = $decrypted;
            }
        }

        if (is_string($value) && $value !== '' && ! str_starts_with($value, 'sha256:')) {
            $computedHash = self::hashTicketToken($value);
            self::rememberRawToken($computedHash, $value);

            return $this->rawTicketToken = $value;
        }

        return $value;
    }

    /**
     * Deliver the raw ticket token exclusively for rendering the attendee ticket QR code.
     * If a settled, unredeemed ticket row only has a legacy database hash without encrypted_qr_payload,
     * transparently rotates a fresh 256-bit CSPRNG token and persists its hash + encrypted payload.
     */
    public function deliverTicketQrToken(): string
    {
        $token = (string) $this->secure_ticket_token;
        if (! (($token === '' || str_starts_with($token, 'sha256:')) && ! $this->isTicketRevoked() && $this->checked_in_at === null)) {
            return $token;
        }

        // Rotate under a row lock so concurrent ticket-page loads cannot each mint a
        // different token and leave the stored hash pointing at a credential nobody holds.
        return DB::transaction(function () {
            $locked = self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $lockedToken = (string) $locked->secure_ticket_token;
            $stillNeedsRotation = ($lockedToken === '' || str_starts_with($lockedToken, 'sha256:'))
                && ! $locked->isTicketRevoked()
                && $locked->checked_in_at === null;

            if (! $stillNeedsRotation) {
                $this->rawTicketToken = $lockedToken;
                $this->setRawAttributes($locked->getAttributes(), true);

                return $lockedToken;
            }

            $freshToken = self::generateSecureTicketToken();
            $hash = self::hashTicketToken($freshToken);
            $nextVersion = max(1, (int) $locked->token_version) + 1;

            $locked->forceFill([
                'secure_ticket_token' => 'sha256:'.$hash,
                'secure_ticket_token_hash' => $hash,
                'encrypted_qr_payload' => self::encryptQrPayload($hash, $freshToken),
                'token_version' => $nextVersion,
                'token_reissued_at' => now(),
            ])->save();

            self::rememberRawToken($hash, $freshToken);
            $this->rawTicketToken = $freshToken;
            $this->setRawAttributes($locked->getAttributes(), true);

            AuditLogService::log(
                action: 'ticket_token_rotated_for_delivery',
                targetEntity: 'orders',
                targetId: (string) $locked->id,
                details: "Ticket {$locked->ticket_code} (Order #{$locked->order_number}) QR delivery token materialised from hash-only storage (v{$nextVersion}).",
                actor: null,
                organizerId: (string) $locked->organizer_id,
                eventId: (string) $locked->event_id
            );

            return $freshToken;
        });
    }

    /**
     * Clear the per-process runtime cache (used in tests to simulate a separate Cloud replica).
     */
    public static function clearRuntimeTokenVault(): void
    {
        self::$runtimeTokenVault = [];
    }

    /**
     * Remember a raw token in per-request memory (multi-replica persistence lives in orders.encrypted_qr_payload).
     */
    private static function rememberRawToken(string $hash, string $rawToken): void
    {
        $hash = strtolower(trim($hash));
        $rawToken = trim($rawToken);
        if ($hash === '' || $rawToken === '' || str_starts_with($rawToken, 'sha256:')) {
            return;
        }

        self::$runtimeTokenVault[$hash] = $rawToken;
    }

    /**
     * Recall a raw token from the per-request runtime cache.
     */
    private static function recallRawToken(string $hash): ?string
    {
        $hash = strtolower(trim($hash));

        return self::$runtimeTokenVault[$hash] ?? null;
    }

    /**
     * Encrypt a raw ticket token bound to its SHA-256 hash using Laravel's APP_KEY encrypter.
     */
    private static function encryptQrPayload(string $hash, string $rawToken): ?string
    {
        try {
            return Crypt::encryptString(json_encode([
                'h' => strtolower(trim($hash)),
                't' => trim($rawToken),
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Decrypt an encrypted_qr_payload value and verify it matches the expected SHA-256 token hash.
     */
    private static function decryptQrPayload(?string $ciphertext, string $expectedHash): ?string
    {
        if (! is_string($ciphertext) || $ciphertext === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($ciphertext), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($payload) || ! isset($payload['h'], $payload['t']) || ! is_string($payload['t'])) {
            return null;
        }

        $normalizedExpected = strtolower(trim($expectedHash));
        if (strtolower((string) $payload['h']) !== $normalizedExpected) {
            return null;
        }

        if (self::hashTicketToken($payload['t']) !== $normalizedExpected) {
            return null;
        }

        return $payload['t'];
    }

    /**
     * Redact any raw admission token (tok_...) so raw tokens are NEVER stored in application or security audit logs.
     */
    public static function redactTokenForLog(string $text): string
    {
        return (string) preg_replace_callback('/\btok_[A-Za-z0-9_-]{4,}\b/', function (array $matches): string {
            return 'tok_[REDACTED:sha256:'.substr(hash('sha256', $matches[0]), 0, 12).']';
        }, $text);
    }

    /**
     * Generate a unique cryptographically random token with 256 bits (32 bytes) of CSPRNG entropy.
     */
    public static function generateSecureTicketToken(): string
    {
        return 'tok_'.bin2hex(random_bytes(32));
    }

    /**
     * Compute the authoritative SHA-256 hash of a raw ticket token.
     */
    public static function hashTicketToken(string $plainToken): string
    {
        $clean = trim($plainToken);
        if (str_starts_with($clean, 'sha256:')) {
            return strtolower(substr($clean, 7));
        }

        return hash('sha256', $clean);
    }

    /**
     * Scope to look up an order by hashing the submitted raw token with SHA-256 and matching the stored hash.
     */
    public function scopeWhereTicketToken(Builder $query, string $rawToken): Builder
    {
        $clean = trim($rawToken);
        $hash = self::hashTicketToken($clean);

        return $query->where(function (Builder $q) use ($hash, $clean) {
            $q->where('secure_ticket_token_hash', $hash)
                ->orWhere('secure_ticket_token', 'sha256:'.$hash)
                ->orWhere(function (Builder $legacy) use ($clean) {
                    $legacy->whereNull('secure_ticket_token_hash')->where('secure_ticket_token', $clean);
                });
        });
    }

    /**
     * Whether this ticket has been revoked either explicitly or via terminal order status.
     */
    public function isTicketRevoked(): bool
    {
        return $this->token_revoked_at !== null
            || in_array($this->status, ['refunded', 'rejected', 'cancelled', 'expired'], true);
    }

    /**
     * Whether payment is settled and the ticket is eligible to display/redeem its admission QR code.
     */
    public function isSettledForAdmission(): bool
    {
        if ($this->isTicketRevoked()) {
            return false;
        }

        return in_array($this->status, ['paid', 'confirmed', 'partially_refunded'], true);
    }

    /**
     * Return the party size (ticket quantity) and tier summary covered by this order's admission pass.
     *
     * @return array{ticket_quantity: int, ticket_summary: string}
     */
    public function ticketAdmissionSummary(): array
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        $ticketLines = $items->filter(fn (OrderItem $item) => $item->line_type === OrderItem::TICKET
            || strtolower((string) $item->category) === 'tickets'
            || ! empty($item->ticket_tier_id));

        if ($ticketLines->isEmpty()) {
            return [
                'ticket_quantity' => 1,
                'ticket_summary' => '1 × Event Admission',
            ];
        }

        $totalQty = (int) $ticketLines->sum(fn (OrderItem $item) => max(1, (int) $item->quantity));
        $parts = $ticketLines->map(fn (OrderItem $item) => max(1, (int) $item->quantity).' × '.$item->name)->values()->all();

        return [
            'ticket_quantity' => max(1, $totalQty),
            'ticket_summary' => implode(', ', $parts),
        ];
    }

    /**
     * Controlled replacement/reissue of the attendee ticket QR token.
     * Immediately invalidates the old token/hash so any copied screenshot ceases to work.
     */
    public function reissueTicketToken(?User $actor = null, string $reason = 'Ticket QR reissued'): string
    {
        if ($this->checked_in_at !== null) {
            throw new OrderPlacementException('Cannot reissue QR token: this ticket has already been redeemed at the gate.');
        }

        if (in_array($this->status, ['refunded', 'rejected', 'cancelled', 'expired'], true)) {
            throw new OrderPlacementException("Cannot reissue QR token for a {$this->status} order.");
        }

        return DB::transaction(function () use ($actor, $reason) {
            $locked = self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            if ($locked->checked_in_at !== null) {
                throw new OrderPlacementException('Cannot reissue QR token: this ticket has already been redeemed at the gate.');
            }

            $newToken = self::generateSecureTicketToken();
            $newHash = self::hashTicketToken($newToken);
            $nextVersion = max(1, (int) $locked->token_version) + 1;

            $locked->forceFill([
                'token_revoked_at' => null,
                'revocation_reason' => null,
                'secure_ticket_token' => $newToken,
                'secure_ticket_token_hash' => $newHash,
                'token_version' => $nextVersion,
                'token_reissued_at' => now(),
            ])->save();

            $this->rawTicketToken = $newToken;
            $this->forceFill([
                'token_revoked_at' => null,
                'revocation_reason' => null,
                'secure_ticket_token' => $newToken,
                'secure_ticket_token_hash' => $newHash,
                'token_version' => $locked->token_version,
                'token_reissued_at' => $locked->token_reissued_at,
            ]);

            AuditLogService::log(
                action: 'ticket_token_reissued',
                targetEntity: 'orders',
                targetId: (string) $locked->id,
                details: "Ticket {$locked->ticket_code} (Order #{$locked->order_number}) QR token reissued (v{$nextVersion}). Old token invalidated. Reason: {$reason}",
                actor: $actor,
                organizerId: (string) $locked->organizer_id,
                eventId: (string) $locked->event_id
            );

            NotificationService::notifyOrder(
                $locked->fresh() ?? $locked,
                'ticket_reissued',
                ['version' => $nextVersion],
                'v'.$nextVersion
            );

            return $newToken;
        });
    }

    /**
     * Immediate server-side revocation of a ticket's QR token.
     */
    public function revokeTicketToken(?User $actor = null, string $reason = 'Administrative revocation'): void
    {
        DB::transaction(function () use ($actor, $reason) {
            $locked = self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $nextVersion = max(1, (int) $locked->token_version) + 1;
            $revokedSentinelHash = hash('sha256', 'revoked_'.bin2hex(random_bytes(32)));

            $locked->forceFill([
                'token_revoked_at' => now(),
                'revocation_reason' => mb_substr(trim($reason) ?: 'Administrative revocation', 0, 255),
                'secure_ticket_token' => 'sha256:'.$revokedSentinelHash,
                'secure_ticket_token_hash' => $revokedSentinelHash,
                'encrypted_qr_payload' => null,
                'token_version' => $nextVersion,
            ])->save();

            $this->rawTicketToken = null;
            $this->forceFill([
                'token_revoked_at' => $locked->token_revoked_at,
                'revocation_reason' => $locked->revocation_reason,
                'secure_ticket_token' => 'sha256:'.$revokedSentinelHash,
                'secure_ticket_token_hash' => $locked->secure_ticket_token_hash,
                'encrypted_qr_payload' => null,
                'token_version' => $locked->token_version,
            ]);

            AuditLogService::log(
                action: 'ticket_token_revoked',
                targetEntity: 'orders',
                targetId: (string) $locked->id,
                details: "Ticket {$locked->ticket_code} (Order #{$locked->order_number}) QR token immediately revoked on server. Reason: {$locked->revocation_reason}",
                actor: $actor,
                organizerId: (string) $locked->organizer_id,
                eventId: (string) $locked->event_id
            );

            NotificationService::notifyOrder(
                $locked->fresh() ?? $locked,
                'ticket_revoked',
                ['reason' => $locked->revocation_reason],
                'v'.$nextVersion
            );
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    /**
     * @return HasMany<Ticket, $this>
     */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'order_id');
    }

    /**
     * @return HasMany<CashPayment, $this>
     */
    public function cashPayments(): HasMany
    {
        return $this->hasMany(CashPayment::class, 'order_id');
    }

    /**
     * @return HasMany<HandoverAuditLog, $this>
     */
    public function handoverLogs(): HasMany
    {
        return $this->hasMany(HandoverAuditLog::class, 'order_id');
    }

    /**
     * Check if this order is verified and ready for food handover.
     */
    public function isEligibleForHandover(): bool
    {
        if ($this->isTicketRevoked()) {
            return false;
        }

        if ($this->authorized_unpaid === true) {
            return true;
        }

        return in_array($this->status, ['paid', 'confirmed', 'partially_refunded'], true)
            && (int) $this->amount_paid_minor >= (int) $this->total_minor;
    }

    public function getPickupNumberAttribute(): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->ticket_code ?: $this->order_number ?: $this->id));
        if (strlen($digits) >= 3) {
            return 'PU-'.substr($digits, -3);
        }

        return 'PU-'.(100 + (abs(crc32((string) $this->id)) % 900));
    }

    /** @return array<string, string> */
    protected function minorUnitPairs(): array
    {
        // packaging_fee is the legacy name for all fees on the order (host and platform), kept for older readers.
        return ['subtotal' => 'subtotal_minor', 'packaging_fee' => 'fees_minor', 'total_amount' => 'total_minor', 'amount_paid' => 'amount_paid_minor'];
    }

    protected function minorUnitCurrency(): string
    {
        return (string) ($this->currency ?: Currency::defaultCode());
    }

    /**
     * @return HasMany<OrderCharge, $this>
     */
    public function charges(): HasMany
    {
        return $this->hasMany(OrderCharge::class);
    }

    /**
     * @return HasMany<OrderAdjustment, $this>
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(OrderAdjustment::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }

    /**
     * @return HasMany<CancellationRequest, $this>
     */
    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(CancellationRequest::class, 'order_id')->orderBy('requested_at');
    }

    /**
     * The booked pickup slot (when the host configured pickup windows).
     *
     * @return BelongsTo<PickupWindow, $this>
     */
    public function pickupWindow(): BelongsTo
    {
        return $this->belongsTo(PickupWindow::class, 'pickup_window_id');
    }

    /**
     * Append-only payment/fulfillment status trail, oldest first.
     *
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Customer-initiated modifications with before/after totals.
     *
     * @return HasMany<OrderModification, $this>
     */
    public function modifications(): HasMany
    {
        return $this->hasMany(OrderModification::class, 'order_id')->latest('created_at');
    }

    /** What is still owed: total less what has been received. Never negative. */
    public function balanceMinor(): int
    {
        return max(0, (int) $this->total_minor - (int) $this->amount_paid_minor);
    }

    /**
     * Add a ticket restriction to this order.
     *
     * @param  string  $type  Restriction type; only 'time_window' is evaluated, and any other type refuses entry
     *                        (App\Support\TicketRestrictionEvaluator)
     * @param  mixed  $value  Restriction value
     */
    public function addTicketRestriction(string $type, mixed $value): void
    {
        $restrictions = $this->ticket_restrictions ?? [];
        $restrictions[] = [
            'type' => $type,
            'value' => $value,
            'added_at' => now()->toIso8601String(),
        ];
        $this->ticket_restrictions = $restrictions;
    }

    /**
     * Check if the ticket has a specific restriction type.
     */
    public function hasTicketRestriction(string $type): bool
    {
        if (empty($this->ticket_restrictions) || ! is_array($this->ticket_restrictions)) {
            return false;
        }

        foreach ($this->ticket_restrictions as $restriction) {
            if (($restriction['type'] ?? '') === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get a specific ticket restriction by type.
     */
    public function getTicketRestriction(string $type): mixed
    {
        if (empty($this->ticket_restrictions) || ! is_array($this->ticket_restrictions)) {
            return null;
        }

        foreach ($this->ticket_restrictions as $restriction) {
            if (($restriction['type'] ?? '') === $type) {
                return $restriction['value'] ?? null;
            }
        }

        return null;
    }
}
