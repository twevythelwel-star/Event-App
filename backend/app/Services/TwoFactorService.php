<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * RFC 6238 TOTP (SHA-1, 30-second step, 6 digits) for authenticator-app two-factor
 * sign-in. Secrets are stored base32-encoded on users.two_factor_secret; a user is
 * "enrolled" only once two_factor_confirmed_at is set by a successful code check.
 */
class TwoFactorService
{
    private const PERIOD = 30;

    private const DIGITS = 6;

    /** Number of adjacent time steps accepted on each side (covers clock drift). */
    private const DRIFT_WINDOWS = 1;

    /** Fresh base32 secret (20 bytes → 32 chars), suitable for otpauth provisioning. */
    public function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public function provisioningUri(User $user, string $secret): string
    {
        $issuer = rawurlencode((string) config('app.name', 'EventBite'));
        $label = $issuer.':'.rawurlencode($user->email);

        return "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&digits=".self::DIGITS.'&period='.self::PERIOD;
    }

    /** Pending sign-in challenges expire after this many seconds. */
    public const CHALLENGE_TTL_SECONDS = 600;

    /** Wrong codes allowed before a pending sign-in is dropped and must start over. */
    public const MAX_CHALLENGE_FAILURES = 5;

    private const RECOVERY_CODE_COUNT = 10;

    /**
     * Park a sign-in that passed its first factor until the second one verifies.
     * Every first-factor path (password, email link, social) goes through here.
     *
     * @param  array{provider: string, provider_id: string, email: ?string}|null  $pendingLink  A social identity to attach once the code verifies.
     */
    public function beginChallenge(Request $request, User $user, bool $remember, string $redirectRoute, ?array $pendingLink = null): void
    {
        $request->session()->put([
            'two_factor.pending_user_id' => $user->id,
            'two_factor.remember' => $remember,
            'two_factor.redirect_route' => $redirectRoute,
            'two_factor.started_at' => now()->getTimestamp(),
            'two_factor.failures' => 0,
            'two_factor.pending_link' => $pendingLink,
        ]);
    }

    /** Drop a parked sign-in (keeps any enrollment-in-progress secret under two_factor.setup_secret). */
    public function clearChallenge(Request $request): void
    {
        $request->session()->forget(array_map(
            fn (string $key) => "two_factor.{$key}",
            ['pending_user_id', 'remember', 'redirect_route', 'started_at', 'failures', 'pending_link']
        ));
    }

    /** True while a parked sign-in is younger than the challenge lifetime. */
    public function challengeIsFresh(Request $request): bool
    {
        $startedAt = (int) $request->session()->get('two_factor.started_at', 0);

        return $request->session()->has('two_factor.pending_user_id')
            && $startedAt > 0
            && now()->getTimestamp() - $startedAt <= self::CHALLENGE_TTL_SECONDS;
    }

    /**
     * Verify a sign-in code for this user: a TOTP that has not been used before, or
     * an unused recovery code (which is then spent).
     */
    public function verifyForUser(User $user, string $code): bool
    {
        $code = trim($code);
        if (preg_match('/^[0-9a-fA-F]{10}-?[0-9a-fA-F]{10}$/', $code)) {
            return $this->useRecoveryCode($user, $code);
        }

        $step = $this->matchingStep((string) $user->two_factor_secret, $code);
        if ($step === null) {
            return false;
        }

        // Replay guard: each time step is accepted once per account. The entry outlives the drift window.
        return Cache::add("two-factor:used:{$user->id}:{$step}", true, self::PERIOD * (2 * self::DRIFT_WINDOWS + 2));
    }

    /**
     * Replace the user's recovery codes. Returns the plain codes to show once; only hashes are stored.
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = bin2hex(random_bytes(5)).'-'.bin2hex(random_bytes(5));
        }

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn (string $code) => hash('sha256', $code), $codes),
        ])->save();

        return $codes;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count((array) ($user->two_factor_recovery_codes ?? []));
    }

    private function useRecoveryCode(User $user, string $code): bool
    {
        $normalized = strtolower(str_replace('-', '', $code));
        $hash = hash('sha256', substr($normalized, 0, 10).'-'.substr($normalized, 10));
        $remaining = array_values((array) ($user->two_factor_recovery_codes ?? []));

        foreach ($remaining as $index => $stored) {
            if (is_string($stored) && hash_equals($stored, $hash)) {
                unset($remaining[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($remaining)])->save();

                return true;
            }
        }

        return false;
    }

    /** True when the user finished enrollment (secret stored AND a code was confirmed). */
    public function isEnrolled(User $user): bool
    {
        return $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null;
    }

    /**
     * Verify a 6-digit code against the secret, allowing ±1 time step for drift.
     * Comparison is constant-time per candidate.
     */
    public function verify(string $secret, string $code): bool
    {
        return $this->matchingStep($secret, $code) !== null;
    }

    /** The time step the code belongs to, or null when it matches none in the drift window. */
    private function matchingStep(string $secret, string $code): ?int
    {
        $code = preg_replace('/\s+/', '', trim($code));
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $key = self::base32Decode($secret);
        if ($key === null) {
            return null;
        }

        $counter = intdiv(time(), self::PERIOD);
        for ($offset = -self::DRIFT_WINDOWS; $offset <= self::DRIFT_WINDOWS; $offset++) {
            $expected = $this->totp($key, $counter + $offset);
            if (hash_equals($expected, $code)) {
                return $counter + $offset;
            }
        }

        return null;
    }

    /** Standard TOTP: HMAC-SHA1 over the 8-byte big-endian counter, dynamic truncation. */
    private function totp(string $key, int $counter): string
    {
        $bin = pack('N*', 0, $counter);
        $hash = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** RFC 4648 base32 without padding (what authenticator apps expect). */
    public static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    /** @return string|null decoded bytes, or null on invalid input */
    public static function base32Decode(string $encoded): ?string
    {
        $encoded = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $encoded) ?? '');
        if ($encoded === '') {
            return null;
        }
        $alphabet = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
        $bits = '';
        foreach (str_split($encoded) as $char) {
            $bits .= str_pad(decbin($alphabet[$char]), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }

        return $bytes === '' ? null : $bytes;
    }
}
