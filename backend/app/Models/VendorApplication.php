<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A business applying to take part in an event as a vendor, exhibitor or sponsor, and the host's decision. */
class VendorApplication extends Model
{
    use HasUuids;

    public const CATEGORIES = [
        'food' => 'Food vendor',
        'merchandise' => 'Merchandise vendor',
        'craft' => 'Craft vendor',
        'exhibitor' => 'Exhibitor',
        'sponsor' => 'Sponsor',
    ];

    public const STATUSES = ['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn'];

    public const FEE_STATUSES = ['not_due' => 'No fee', 'unpaid' => 'Fee due', 'paid' => 'Fee paid', 'waived' => 'Fee waived'];

    public const CONTRACT_STATUSES = ['not_required' => 'No contract needed', 'sent' => 'Contract sent', 'signed' => 'Contract signed', 'expired' => 'Contract expired'];

    public const PAYOUT_STATUSES = ['not_due' => 'No payout due', 'settled' => 'Payout settled'];

    protected $fillable = ['event_id', 'user_id', 'offer_id', 'category', 'business_name', 'contact_name', 'email', 'phone', 'description',
        'website', 'needs', 'show_publicly', 'status', 'decision_note', 'decided_by', 'decided_at', 'booth_label', 'venue_area_id', 'fee_minor', 'fee_status',
        'contract_status', 'contract_reference', 'insurance_expires_at',
        'payout_status', 'payout_amount_minor', 'payout_reference', 'payout_settled_at', 'documents'];

    protected $casts = ['show_publicly' => 'boolean', 'decided_at' => 'datetime', 'fee_minor' => 'integer',
        'insurance_expires_at' => 'date', 'payout_settled_at' => 'datetime', 'payout_amount_minor' => 'integer', 'documents' => 'array'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<VendorOffer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(VendorOffer::class, 'offer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }
}
