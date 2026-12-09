<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TenantRole;
use Database\Factories\OrganizerFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organizer extends Model
{
    /** @use HasFactory<OrganizerFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'status',
        'default_currency',
        'business_location',
        'bio',
        'social_links',
        'flyer_storage_prefix',
        'payment_settings',
        'branding',
        'stripe_account_id',
        'stripe_connect_status',
        'stripe_connect_updated_at',
        'business_suite_enabled',
        'business_suite_since',
    ];

    protected $casts = [
        'payment_settings' => 'array',
        'branding' => 'array',
        'social_links' => 'array',
        'stripe_connect_updated_at' => 'datetime',
        'business_suite_enabled' => 'boolean',
        'business_suite_since' => 'datetime',
    ];

    /**
     * * Users associated with this organizer with their respective TenantRole.
     *
     * @return HasMany<OrganizerUser, $this>
     */
    public function organizerUsers(): HasMany
    {
        return $this->hasMany(OrganizerUser::class, 'organizer_id');
    }

    /**
     * Check if a specific user has an authorized role on this organizer.
     */
    public function hasUserRole(int $userId, TenantRole $requiredRole): bool
    {
        return $this->organizerUsers()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->where('role', $requiredRole->value)
            ->exists();
    }

    /**
     * A verified organizer has at least one active owner whose latest government ID
     * review is Approved and unexpired: the same check that lets a host publish.
     */
    public function isVerified(): bool
    {
        $ownerIds = $this->organizerUsers()
            ->where('is_active', true)
            ->where('role', TenantRole::EVENT_OWNER->value)
            ->pluck('user_id');

        foreach ($ownerIds as $ownerId) {
            $latest = HostIdentityVerification::where('user_id', $ownerId)->latest()->first();
            if ($latest?->isApprovedAndValid()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Public storefront branding kept in the branding column next to private keys.
     *
     * @return array{tagline: ?string, accent: ?string, logo_url: ?string}
     */
    public function publicBranding(): array
    {
        $branding = (array) ($this->branding ?? []);
        $accent = is_string($branding['accent'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $branding['accent']) ? strtolower($branding['accent']) : null;
        $tagline = is_string($branding['tagline'] ?? null) ? trim($branding['tagline']) : '';
        $logoUrl = is_string($branding['logo_url'] ?? null) ? $branding['logo_url'] : '';

        return [
            'tagline' => $tagline !== '' ? $tagline : null,
            'accent' => $accent,
            'logo_url' => $logoUrl !== '' ? $logoUrl : null,
        ];
    }
}
