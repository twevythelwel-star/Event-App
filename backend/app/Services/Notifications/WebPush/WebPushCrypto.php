<?php

declare(strict_types=1);

namespace App\Services\Notifications\WebPush;

use InvalidArgumentException;
use RuntimeException;

/**
 * The cryptography of standard Web Push, with PHP's OpenSSL extension only (no third-party package):
 *
 *  - RFC 8291 message encryption: ECDH (P-256) with the browser's key, HKDF-SHA-256, AES-128-GCM, sent as one
 *    "aes128gcm" record (RFC 8188) so only that browser can read the notification.
 *  - RFC 8292 VAPID: an ES256-signed JWT identifying EventBite to the browser vendor's push service.
 *
 * Keys travel as base64url: the VAPID public key and browser keys as 65-byte uncompressed points, the VAPID
 * private key as its 32-byte scalar.
 */
final class WebPushCrypto
{
    /** DER prefix of a P-256 SubjectPublicKeyInfo, followed by the 65-byte uncompressed point. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private const RECORD_SIZE = 4096;

    /**
     * A new VAPID key pair for config: ['public' => base64url point, 'private' => base64url scalar].
     *
     * @return array{public: string, private: string}
     */
    public static function generateVapidKeys(): array
    {
        [$private, $public] = self::newKeyPair();

        return ['public' => self::base64UrlEncode($public), 'private' => self::base64UrlEncode($private)];
    }

    /**
     * Encrypt a payload for one browser subscription.
     *
     * @param  string  $userAgentPublicKey  base64url p256dh key of the subscription
     * @param  string  $userAgentAuth  base64url auth secret of the subscription
     * @return string the request body (aes128gcm header + ciphertext)
     */
    public static function encrypt(string $payload, string $userAgentPublicKey, string $userAgentAuth): string
    {
        $uaPublic = self::base64UrlDecode($userAgentPublicKey);
        $authSecret = self::base64UrlDecode($userAgentAuth);
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new InvalidArgumentException('The subscription public key is not an uncompressed P-256 point.');
        }
        if (strlen($authSecret) < 16) {
            throw new InvalidArgumentException('The subscription auth secret is too short.');
        }
        // One record holds payload, delimiter and 16-byte tag; push services cap bodies near 4 KB.
        if (strlen($payload) > self::RECORD_SIZE - 17 - 86) {
            throw new InvalidArgumentException('The notification payload is too large for Web Push.');
        }

        [$asPrivate, $asPublic] = self::newKeyPair();
        $ecdhSecret = self::ecdh($asPrivate, $asPublic, $uaPublic);

        $ikm = hash_hkdf('sha256', $ecdhSecret, 32, "WebPush: info\x00".$uaPublic.$asPublic, $authSecret);
        $salt = random_bytes(16);
        $contentKey = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = '';
        $ciphertext = openssl_encrypt($payload."\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Web Push encryption failed.');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(strlen($asPublic)).$asPublic.$ciphertext.$tag;
    }

    /**
     * The Authorization header value for one push service: "vapid t=<jwt>, k=<public key>".
     */
    public static function vapidAuthorization(string $endpoint, string $subject, string $vapidPublicKey, string $vapidPrivateKey, ?int $now = null): string
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new InvalidArgumentException('A push endpoint must be an https URL.');
        }
        $audience = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        $header = self::base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => ($now ?? time()) + 12 * 3600,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));
        $signingInput = $header.'.'.$claims;

        $publicPoint = self::base64UrlDecode($vapidPublicKey);
        $privateKey = openssl_pkey_get_private(self::privateKeyPem(self::base64UrlDecode($vapidPrivateKey), $publicPoint));
        if ($privateKey === false) {
            throw new RuntimeException('The VAPID private key is not valid.');
        }
        $derSignature = '';
        if (! openssl_sign($signingInput, $derSignature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the VAPID token.');
        }

        return 'vapid t='.$signingInput.'.'.self::base64UrlEncode(self::derSignatureToRaw($derSignature)).', k='.$vapidPublicKey;
    }

    /** PEM SubjectPublicKeyInfo for a 65-byte uncompressed P-256 point. */
    public static function publicKeyPem(string $point): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode((string) hex2bin(self::P256_SPKI_PREFIX).$point), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** PEM SEC1 private key from its 32-byte scalar and 65-byte public point. */
    public static function privateKeyPem(string $scalar, string $point): string
    {
        if (strlen($scalar) !== 32 || strlen($point) !== 65) {
            throw new InvalidArgumentException('A P-256 key needs a 32-byte scalar and a 65-byte public point.');
        }
        $der = "\x30\x77\x02\x01\x01\x04\x20".$scalar
            ."\xa0\x0a\x06\x08".hex2bin('2a8648ce3d030107')
            ."\xa1\x44\x03\x42\x00".$point;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    /** ECDSA DER signature (SEQUENCE of two INTEGERs) to the 64-byte r||s form JWS uses. */
    public static function derSignatureToRaw(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset]) !== 0x02) {
                throw new RuntimeException('Unexpected ECDSA signature encoding.');
            }
            $length = ord($der[$offset + 1]);
            $integer = ltrim(substr($der, $offset + 2, $length), "\x00");
            $raw .= str_pad($integer, 32, "\x00", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $raw;
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr(trim($value), '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url value.');
        }

        return $decoded;
    }

    /**
     * A fresh P-256 key pair as [32-byte scalar, 65-byte uncompressed point].
     *
     * @return array{0: string, 1: string}
     */
    private static function newKeyPair(): array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = openssl_pkey_new($options);
        if ($key === false) {
            // Some builds (Windows PHP without OPENSSL_CONF) cannot find openssl.cnf; key generation needs none of it.
            $key = openssl_pkey_new($options + ['config' => self::minimalOpenSslConfig()]);
        }
        while (openssl_error_string() !== false) {
            // Drain OpenSSL's error queue so stale config warnings do not surface in later calls.
        }
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if ($details === false || ! isset($details['ec']['d'], $details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Could not generate a P-256 key (is the OpenSSL extension configured?).');
        }
        $pad = fn (string $v) => str_pad($v, 32, "\x00", STR_PAD_LEFT);

        return [$pad($details['ec']['d']), "\x04".$pad($details['ec']['x']).$pad($details['ec']['y'])];
    }

    /** Path to an empty-but-valid OpenSSL config, written once to the temp directory. */
    private static function minimalOpenSslConfig(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eventbite-webpush-openssl.cnf';
        if (! is_file($path)) {
            file_put_contents($path, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
        }

        return $path;
    }

    /** ECDH shared secret between our scalar and the peer's public point. */
    private static function ecdh(string $scalar, string $point, string $peerPoint): string
    {
        $private = openssl_pkey_get_private(self::privateKeyPem($scalar, $point));
        $peer = openssl_pkey_get_public(self::publicKeyPem($peerPoint));
        $secret = ($private !== false && $peer !== false) ? openssl_pkey_derive($peer, $private, 32) : false;
        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('Web Push key agreement failed.');
        }

        return $secret;
    }
}
