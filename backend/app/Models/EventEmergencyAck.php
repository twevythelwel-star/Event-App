<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventEmergencyAck extends Model
{
    use HasUuids;

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected $fillable = ['announcement_id', 'user_id', 'acked_at'];

    protected $casts = ['acked_at' => 'datetime'];

    /**
     * @return BelongsTo<EventEmergencyAnnouncement, $this>
     */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(EventEmergencyAnnouncement::class, 'announcement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
