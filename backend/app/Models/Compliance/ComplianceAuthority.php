<?php

declare(strict_types=1);

namespace App\Models\Compliance;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An agency that regulates food or alcohol in a jurisdiction, with its official website and rules.
 *
 * Review columns, added to both record tables by one closure in 2026_11_07_000058 (which static analysis cannot read):
 *
 * @property string $status
 * @property string|null $source_url
 * @property string|null $source_title
 * @property bool $source_confirmed_official
 * @property Carbon|null $effective_date
 * @property Carbon|null $last_verified_date
 * @property Carbon|null $next_review_date
 * @property string|null $admin_notes
 * @property string|null $research_notes
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 */
class ComplianceAuthority extends Model
{
    use ReviewedRecord;

    public const RECORD_TYPE = 'authority';

    public const AREAS = [
        'food' => 'Food safety and food service',
        'agriculture' => 'Agriculture',
        'alcohol' => 'Alcohol licensing and control',
        'revenue' => 'Revenue and taxation',
        'general' => 'General',
    ];

    protected $fillable = ['jurisdiction_id', 'area', 'role', 'name', 'website_url', 'legislation_url', 'legislation_title', ...self::REVIEW_FIELDS];

    protected $casts = self::REVIEW_CASTS;

    /**
     * @return HasMany<ComplianceRequirement, $this>
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(ComplianceRequirement::class, 'authority_id');
    }
}
