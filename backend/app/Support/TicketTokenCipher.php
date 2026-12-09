<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Crypt;

/**
 * The cryptography behind an admission credential: a raw `tok_…` token is generated from 256 bits of CSPRNG
 * entropy, stored only as its SHA-256 hash, and kept deliverable across replicas as APP_KEY ciphertext bound to
 * that hash. Raw tokens seen in this process are cached in memory so a page that just minted one can show it
 * without decrypting. Nothing here touches the database: Order decides when a token is stored, rotated or revoked.
 */
final class TicketTokenCipher
{
    /** @var array<string, string> raw tokens seen in this process, by hash */
    private static array $vault = [];

    public static function generate(): string
    {
        return 'tok_'.bin2hex(random_bytes(32));
    }

    /** The SHA-256 hash of a raw token; a value already written as `sha256:<hash>` gives its hash back. */
    public static function hash(string $plainToken): string
    {
        $clean = trim($plainToken);
        if (str_starts_with($clean, 'sha256:')) {
            return strtolower(substr($clean, 7));
        }

        return hash('sha256', $clean);
    }

    /** Ciphertext of the raw token bound to its hash, or null when it cannot be encrypted. */
    public static function encrypt(string $hash, string $rawToken): ?string
    {
        try {
            return Crypt::encryptString(json_encode([
                'h' => strtolower(trim($hash)),
                't' => trim($rawToken),
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return null;
        }
    }

    /** The raw token in the ciphertext, only when it is bound to the expected hash and hashes to it. */
    public static function decrypt(?string $ciphertext, string $expectedHash): ?string
    {
        if (! is_string($ciphertext) || $ciphertext === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($ciphertext), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($payload) || ! isset($payload['h'], $payload['t']) || ! is_string($payload['t'])) {
            return null;
        }

        $normalizedExpected = strtolower(trim($expectedHash));
        if (strtolower((string) $payload['h']) !== $normalizedExpected || self::hash($payload['t']) !== $normalizedExpected) {
            return null;
        }

        return $payload['t'];
    }

    public static function remember(string $hash, string $rawToken): void
    {
        $hash = strtolower(trim($hash));
        $rawToken = trim($rawToken);
        if ($hash === '' || $rawToken === '' || str_starts_with($rawToken, 'sha256:')) {
            return;
        }

        self::$vault[$hash] = $rawToken;
    }

    public static function recall(string $hash): ?string
    {
        return self::$vault[strtolower(trim($hash))] ?? null;
    }

    /** Forget every remembered token (tests use it to stand in for a separate replica). */
    public static function forgetAll(): void
    {
        self::$vault = [];
    }

    /** Replace any raw `tok_…` token in the text with a short hash, so logs never hold a usable credential. */
    public static function redact(string $text): string
    {
        return (string) preg_replace_callback('/\btok_[A-Za-z0-9_-]{4,}\b/', function (array $matches): string {
            return 'tok_[REDACTED:sha256:'.substr(hash('sha256', $matches[0]), 0, 12).']';
        }, $text);
    }
}
