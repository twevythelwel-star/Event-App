<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One admission of a pass at one event — unique per (pass, event). */
class PassRedemption extends Model
{
    use HasUuids;

    protected $fillable = ['pass_purchase_id', 'event_id', 'verified_by', 'checked_in_at'];

    protected $casts = ['checked_in_at' => 'datetime'];

    /**
     * @return BelongsTo<PassPurchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PassPurchase::class, 'pass_purchase_id');
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
