<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Notifications\WebPush\WebPushCrypto;
use PHPUnit\Framework\TestCase;

/**
 * Plays the browser's side of RFC 8291/8292: whatever EventBite encrypts, the subscribed browser can decrypt,
 * and the VAPID token verifies against the advertised public key.
 */
class WebPushCryptoTest extends TestCase
{
    public function test_a_payload_encrypted_for_a_subscription_decrypts_with_the_browsers_keys(): void
    {
        $browser = WebPushCrypto::generateVapidKeys(); // any P-256 pair stands in for the browser's keys
        $authSecret = random_bytes(16);
        $payload = '{"title":"Food ready","body":"Order ORD-1 is ready at Grill A"}';

        $body = WebPushCrypto::encrypt($payload, $browser['public'], WebPushCrypto::base64UrlEncode($authSecret));

        $salt = substr($body, 0, 16);
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $keyIdLength = ord($body[20]);
        $this->assertSame(65, $keyIdLength);
        $serverPublic = substr($body, 21, $keyIdLength);
        $sealed = substr($body, 21 + $keyIdLength);

        $uaPublic = WebPushCrypto::base64UrlDecode($browser['public']);
        $uaPrivate = openssl_pkey_get_private(WebPushCrypto::privateKeyPem(WebPushCrypto::base64UrlDecode($browser['private']), $uaPublic));
        $ecdh = openssl_pkey_derive(openssl_pkey_get_public(WebPushCrypto::publicKeyPem($serverPublic)), $uaPrivate, 32);

        $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\x00".$uaPublic.$serverPublic, $authSecret);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
        $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($sealed, -16));

        $this->assertSame($payload."\x02", $plain);
    }

    public function test_the_vapid_token_is_scoped_to_the_push_service_and_signed_by_our_key(): void
    {
        $vapid = WebPushCrypto::generateVapidKeys();
        $header = WebPushCrypto::vapidAuthorization('https://fcm.googleapis.com/fcm/send/abc123', 'mailto:ops@eventbite.test', $vapid['public'], $vapid['private'], 1_800_000_000);

        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header);
        preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header, $m);

        $claims = json_decode(WebPushCrypto::base64UrlDecode($m[2]), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame(1_800_000_000 + 43200, $claims['exp']);
        $this->assertSame($vapid['public'], $m[4]);

        $raw = WebPushCrypto::base64UrlDecode($m[3]);
        $this->assertSame(64, strlen($raw));
        $integer = function (string $half): string {
            $half = ltrim($half, "\x00");
            if ($half === '' || (ord($half[0]) & 0x80)) {
                $half = "\x00".$half;
            }

            return "\x02".chr(strlen($half)).$half;
        };
        $sequence = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32));
        $der = "\x30".chr(strlen($sequence)).$sequence;

        $public = openssl_pkey_get_public(WebPushCrypto::publicKeyPem(WebPushCrypto::base64UrlDecode($vapid['public'])));
        $this->assertSame(1, openssl_verify($m[1].'.'.$m[2], $der, $public, OPENSSL_ALGO_SHA256));
    }

    public function test_a_non_https_endpoint_is_refused(): void
    {
        $vapid = WebPushCrypto::generateVapidKeys();
        $this->expectException(\InvalidArgumentException::class);
        WebPushCrypto::vapidAuthorization('http://evil.test/push', 'mailto:ops@eventbite.test', $vapid['public'], $vapid['private']);
    }
}
