<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Refund and cancellation policy columns (added to events and host_payment_policies in one migration loop, which
 * static analysis cannot read):
 *
 * @property string $refund_policy_mode
 * @property string $host_cancellation_policy
 * @property string $postponement_policy
 * @property string $weather_cancellation_policy
 * @property int|null $food_order_cancellation_deadline_hours
 * @property int|null $food_order_modification_deadline_hours
 * @property array<int, string>|null $non_refundable_ticket_categories
 *
 * Payment method switches (added in a migration loop, 2026_10_30_000021) and the Cash App handle (2026_11_23_000098):
 * @property bool $enable_card
 * @property bool $enable_cash_app_pay
 * @property bool $enable_paypal
 * @property bool $enable_zelle
 * @property bool $enable_cashapp
 * @property bool $enable_bank
 * @property string|null $cashapp_handle
 */
class HostPaymentPolicy extends Model
{
    use BelongsToTenant, HasFactory, HasUuids;

    protected $table = 'host_payment_policies';

    protected $fillable = [
        'id',
        'organizer_id',
        'enable_cash',
        // Which payment methods this organizer offers (added with payment processing, migration 000021)
        'enable_card',
        'enable_cash_app_pay',
        'enable_paypal',
        'enable_zelle',
        'enable_cashapp',
        'enable_bank',
        'cash_overpayment_rule',
        'cash_underpayment_rule',
        'zelle_instructions',
        'cash_app_instructions',
        'zelle_handle',
        'cashapp_handle',
        'bank_transfer_instructions',
        'require_transfer_reference',
        'require_sender_name',
        'require_receipt_snapshot',
        'partial_payments_enabled',
        'deposit_percentage',
        'auto_email_receipt',
        'auto_sms_receipt',
        'refund_policy_deadline_hours',
        'refund_policy_notes',
        'refund_policy_mode',
        'host_cancellation_policy',
        'postponement_policy',
        'weather_cancellation_policy',
        'food_order_cancellation_deadline_hours',
        'food_order_modification_deadline_hours',
        'non_refundable_ticket_categories',
    ];

    protected $casts = [
        'enable_cash' => 'boolean',
        'enable_card' => 'boolean',
        'enable_cash_app_pay' => 'boolean',
        'enable_paypal' => 'boolean',
        'enable_zelle' => 'boolean',
        'enable_cashapp' => 'boolean',
        'enable_bank' => 'boolean',
        'require_transfer_reference' => 'boolean',
        'require_sender_name' => 'boolean',
        'require_receipt_snapshot' => 'boolean',
        'partial_payments_enabled' => 'boolean',
        'deposit_percentage' => 'integer',
        'auto_email_receipt' => 'boolean',
        'auto_sms_receipt' => 'boolean',
        'refund_policy_deadline_hours' => 'integer',
        'food_order_cancellation_deadline_hours' => 'integer',
        'food_order_modification_deadline_hours' => 'integer',
        'non_refundable_ticket_categories' => 'array',
    ];

    /** Store the Cash App handle canonically: always with the leading $. */
    protected function cashappHandle(): Attribute
    {
        return Attribute::make(set: function (?string $value): ?string {
            $value = trim((string) $value);
            if ($value === '') {
                return null;
            }

            return Str::startsWith($value, '$') ? $value : '$'.$value;
        });
    }

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class, 'organizer_id');
    }

    /**
     * Check if payment method can be enabled based on host location eligibility.
     */
    public function canEnableMethod(string $methodId, string $location): bool
    {
        if ($methodId === 'cash' || $methodId === 'bank' || $methodId === 'bank_transfer') {
            return true;
        }

        if ($methodId === 'zelle' || $methodId === 'cashapp') {
            return strtoupper($location) === 'US';
        }

        return false;
    }
}
