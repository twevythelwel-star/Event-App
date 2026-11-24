<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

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
        $code = preg_replace('/\s+/', '', trim($code));
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $key = self::base32Decode($secret);
        if ($key === null) {
            return false;
        }

        $counter = intdiv(time(), self::PERIOD);
        for ($offset = -self::DRIFT_WINDOWS; $offset <= self::DRIFT_WINDOWS; $offset++) {
            $expected = $this->totp($key, $counter + $offset);
            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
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
