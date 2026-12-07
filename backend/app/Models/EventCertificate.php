<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A certificate of attendance issued for a settled, attended order. One per order. */
class EventCertificate extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'order_id', 'user_id', 'attendee_name', 'code', 'issued_at'];

    protected $casts = ['issued_at' => 'datetime'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    public function verifyUrl(): string
    {
        return route('certificates.verify', $this->code);
    }
}
