<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit record for attendee/customer data exports (GDPR accountability).
 * Every export — successful or failed — writes one row describing who exported
 * what, for which event, with which filters and in which format.
 */
class DataExportLog extends Model
{
    use HasUuids;

    public const FORMATS = ['csv', 'json', 'pdf'];

    protected $fillable = [
        'organizer_id',
        'event_id',
        'user_id',
        'format',
        'filters',
        'row_count',
        'anonymized',
        'status',
        'ip_address',
        'user_agent',
        'error',
    ];

    protected $casts = [
        'filters' => 'array',
        'row_count' => 'integer',
        'anonymized' => 'boolean',
    ];

    /**
     * Export history is append-only: no application code path may rewrite or remove a record.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Data export audit records are immutable.');
        });

        static::deleting(function () {
            throw new \LogicException('Data export audit records cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
