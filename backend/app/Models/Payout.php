<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One scheduled disbursement run for an organizer: the settlements it carries, the gross
 * collected, the fees taken and the net amount sent. Statuses move scheduled → processing →
 * completed (or failed/cancelled); completion is only ever recorded from a verified source.
 */
class Payout extends Model
{
    use BelongsToTenant, HasUuids;

    public const SCHEDULED = 'scheduled';

    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const SCHEDULES = ['daily', 'weekly', 'monthly'];

    protected $fillable = [
        'organizer_id',
        'status',
        'schedule',
        'method',
        'gross_minor',
        'fees_minor',
        'net_minor',
        'currency',
        'scheduled_for',
        'initiated_at',
        'completed_at',
        'provider_reference',
        'failure_reason',
        'metadata',
    ];

    protected $casts = [
        'gross_minor' => 'integer',
        'fees_minor' => 'integer',
        'net_minor' => 'integer',
        'scheduled_for' => 'date',
        'initiated_at' => 'datetime',
        'completed_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * @return HasMany<Settlement, $this>
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class);
    }

    public function net(): Money
    {
        return Money::ofMinor((int) $this->net_minor, (string) $this->currency);
    }
}
