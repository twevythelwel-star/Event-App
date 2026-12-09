<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Models\OrganizerApiKey;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Read-only REST API keys for organizers. A key is "ebk_" plus 40 random characters; only its SHA-256 is stored,
 * so a lost key can't be recovered, only revoked and replaced.
 */
final class OrganizerApiKeyService
{
    public const PREFIX = 'ebk_';

    public const MAX_ACTIVE_KEYS = 10;

    /** @return array{key: OrganizerApiKey, token: string} the token is shown to the owner once */
    public function issue(string $organizerId, User $creator, string $name): array
    {
        $active = OrganizerApiKey::where('organizer_id', $organizerId)->usable()->count();
        if ($active >= self::MAX_ACTIVE_KEYS) {
            throw new \InvalidArgumentException('Revoke an unused key first: an organizer can have at most '.self::MAX_ACTIVE_KEYS.' active keys.');
        }
        $token = self::PREFIX.Str::random(40);
        $key = OrganizerApiKey::create([
            'organizer_id' => $organizerId,
            'created_by' => $creator->id,
            'name' => trim($name),
            'prefix' => substr($token, 0, 10),
            'token_hash' => hash('sha256', $token),
        ]);

        return ['key' => $key, 'token' => $token];
    }

    public function revoke(string $organizerId, string $keyId): void
    {
        OrganizerApiKey::where('organizer_id', $organizerId)->whereKey($keyId)->usable()->firstOrFail()
            ->forceFill(['revoked_at' => now()])->save();
    }

    /** The usable key a bearer token belongs to, or null. */
    public function authenticate(string $token): ?OrganizerApiKey
    {
        if (! str_starts_with($token, self::PREFIX) || strlen($token) > 80) {
            return null;
        }
        $key = OrganizerApiKey::usable()->where('token_hash', hash('sha256', $token))->first();
        // A lookup by hash is already constant-time with respect to the secret; last-use is tracked coarsely.
        if ($key && ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute()))) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $key;
    }
}
