<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\PasskeyCredential;
use App\Models\User;
use App\Services\AuditLogService;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pure-PHP W3C WebAuthn Level 2/3 Relying Party verifier for Passkeys (Face ID, Touch ID, Windows Hello, Security Keys).
 *
 * Uses PHP's native OpenSSL P-256 (ES256, alg -7) and RSA (RS256, alg -257) primitives plus a minimal
 * RFC 8949 CBOR/COSE decoder so zero external Composer packages are required.
 */
final class WebAuthnService
{
    private const FLAG_USER_PRESENT = 0x01;

    private const FLAG_USER_VERIFIED = 0x04;

    private const FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;

    public static function rpIdFromHost(string $host): string
    {
        $clean = strtolower(trim($host));
        if (str_contains($clean, ':')) {
            $clean = explode(':', $clean, 2)[0];
        }

        return $clean !== '' ? $clean : 'localhost';
    }

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $normalized = strtr(trim($encoded), '-_', '+/');
        $pad = strlen($normalized) % 4;
        if ($pad > 0) {
            $normalized .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($normalized, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Malformed base64url WebAuthn field.');
        }

        return $decoded;
    }

    /**
     * Build navigator.credentials.create() PublicKeyCredentialCreationOptions payload.
     *
     * @return array{challenge: string, publicKey: array<string, mixed>}
     */
    public function registrationOptions(User $user, string $rpId): array
    {
        $challenge = self::base64UrlEncode(random_bytes(32));
        $existing = PasskeyCredential::where('user_id', $user->id)
            ->get(['credential_id', 'transports'])
            ->map(function (PasskeyCredential $cred): array {
                $descriptor = [
                    'type' => 'public-key',
                    'id' => $cred->credential_id,
                ];
                if (is_array($cred->transports) && $cred->transports !== []) {
                    $descriptor['transports'] = array_values(array_filter(array_map('strval', $cred->transports)));
                }

                return $descriptor;
            })
            ->values()
            ->all();

        return [
            'challenge' => $challenge,
            'publicKey' => [
                'challenge' => $challenge,
                'rp' => [
                    'name' => (string) config('app.name', 'EventBite'),
                    'id' => $rpId,
                ],
                'user' => [
                    'id' => self::base64UrlEncode('eb-user-'.$user->id),
                    'name' => (string) $user->email,
                    'displayName' => (string) ($user->name ?: $user->email),
                ],
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],
                    ['type' => 'public-key', 'alg' => -257],
                ],
                'timeout' => 60000,
                'attestation' => 'none',
                'authenticatorSelection' => [
                    'residentKey' => 'preferred',
                    'userVerification' => 'preferred',
                ],
                'excludeCredentials' => $existing,
            ],
        ];
    }

    /**
     * Verify an attestation response and register a new PasskeyCredential for the user.
     *
     * @param  array{
     *   credential_id: string,
     *   client_data_json: string,
     *   attestation_object?: string|null,
     *   authenticator_data?: string|null,
     *   public_key_spki?: string|null,
     *   algorithm?: int|null,
     *   name?: string|null,
     *   transports?: list<string>|null
     * }  $payload
     */
    public function verifyRegistration(User $user, string $expectedChallenge, string $rpId, array $payload): PasskeyCredential
    {
        $credentialId = trim((string) $payload['credential_id']);
        $rawCredId = self::base64UrlDecode($credentialId);
        if ($rawCredId === '' || strlen($credentialId) > 512) {
            throw new InvalidArgumentException('Invalid passkey credential identifier.');
        }

        if (PasskeyCredential::where('credential_id', $credentialId)->exists()) {
            throw new InvalidArgumentException('This passkey is already registered.');
        }

        $clientDataRaw = self::base64UrlDecode((string) $payload['client_data_json']);
        $this->verifyClientData($clientDataRaw, 'webauthn.create', $expectedChallenge, $rpId);

        $pem = null;
        $algorithm = (int) ($payload['algorithm'] ?? -7);
        $signCount = 0;

        if (! empty($payload['attestation_object'])) {
            $attestationRaw = self::base64UrlDecode((string) $payload['attestation_object']);
            $offset = 0;
            $decoded = self::decodeCbor($attestationRaw, $offset);
            if (! is_array($decoded) || ! isset($decoded['authData']) || ! is_string($decoded['authData'])) {
                throw new InvalidArgumentException('Attestation object does not contain valid authData.');
            }
            $parsed = $this->parseAttestedAuthData($decoded['authData'], $rpId, $rawCredId);
            $signCount = $parsed['sign_count'];
            $pem = $parsed['public_key_pem'];
            $algorithm = $parsed['algorithm'];
        } elseif (! empty($payload['authenticator_data']) && ! empty($payload['public_key_spki'])) {
            $authData = self::base64UrlDecode((string) $payload['authenticator_data']);
            $header = $this->verifyAuthenticatorHeader($authData, $rpId);
            $signCount = $header['sign_count'];
            $spkiDer = self::base64UrlDecode((string) $payload['public_key_spki']);
            $pem = self::derToPem($spkiDer);
        } else {
            throw new InvalidArgumentException('Passkey registration requires attestation data or an SPKI public key.');
        }

        $keyHandle = openssl_pkey_get_public($pem);
        if ($keyHandle === false) {
            throw new InvalidArgumentException('Authenticator returned an unsupported public key.');
        }

        $transports = null;
        if (! empty($payload['transports'])) {
            $allowed = ['usb', 'nfc', 'ble', 'hybrid', 'internal'];
            $filtered = array_values(array_intersect(array_map('strval', $payload['transports']), $allowed));
            $transports = $filtered !== [] ? $filtered : null;
        }

        $label = trim((string) ($payload['name'] ?? ''));
        if ($label === '') {
            $label = 'Passkey added '.now()->format('M j, Y');
        }

        $credential = PasskeyCredential::create([
            'user_id' => $user->id,
            'credential_id' => $credentialId,
            'name' => mb_substr($label, 0, 120),
            'public_key_pem' => $pem,
            'algorithm' => $algorithm,
            'sign_count' => $signCount,
            'transports' => $transports,
        ]);

        AuditLogService::log(
            action: 'passkey_registered',
            targetEntity: 'passkey_credentials',
            targetId: (string) $credential->id,
            details: "User registered passkey '{$credential->name}'.",
            actor: $user,
        );

        return $credential;
    }

    /**
     * Build navigator.credentials.get() PublicKeyCredentialRequestOptions payload.
     *
     * @return array{challenge: string, publicKey: array<string, mixed>}
     */
    public function authenticationOptions(?string $email, string $rpId): array
    {
        $challenge = self::base64UrlEncode(random_bytes(32));
        $allowCredentials = [];

        $normalizedEmail = strtolower(trim((string) $email));
        if ($normalizedEmail !== '' && filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            $user = User::whereRaw('LOWER(email) = ?', [$normalizedEmail])->where('status', 'active')->first();
            if ($user !== null) {
                $allowCredentials = PasskeyCredential::where('user_id', $user->id)
                    ->get(['credential_id', 'transports'])
                    ->map(function (PasskeyCredential $cred): array {
                        $descriptor = [
                            'type' => 'public-key',
                            'id' => $cred->credential_id,
                        ];
                        if (is_array($cred->transports) && $cred->transports !== []) {
                            $descriptor['transports'] = array_values(array_filter(array_map('strval', $cred->transports)));
                        }

                        return $descriptor;
                    })
                    ->values()
                    ->all();
            }
        }

        return [
            'challenge' => $challenge,
            'publicKey' => [
                'challenge' => $challenge,
                'rpId' => $rpId,
                'timeout' => 60000,
                'userVerification' => 'preferred',
                'allowCredentials' => $allowCredentials,
            ],
        ];
    }

    /**
     * Verify a WebAuthn assertion signature and enforce sign-counter progression.
     *
     * @param  array{credential_id: string, client_data_json: string, authenticator_data: string, signature: string}  $payload
     * @return array{user: User, credential: PasskeyCredential, user_verified: bool}
     */
    public function verifyAuthentication(string $expectedChallenge, string $rpId, array $payload): array
    {
        $credentialId = trim((string) $payload['credential_id']);
        $credential = PasskeyCredential::where('credential_id', $credentialId)->with('user')->first();
        if ($credential === null || $credential->user === null || ! $credential->user->isActive()) {
            throw new InvalidArgumentException('No active account matched that passkey.');
        }

        $clientDataRaw = self::base64UrlDecode((string) $payload['client_data_json']);
        $this->verifyClientData($clientDataRaw, 'webauthn.get', $expectedChallenge, $rpId);

        $authData = self::base64UrlDecode((string) $payload['authenticator_data']);
        $header = $this->verifyAuthenticatorHeader($authData, $rpId);

        $signatureRaw = self::base64UrlDecode((string) $payload['signature']);
        $signedPayload = $authData.hash('sha256', $clientDataRaw, true);

        $verified = openssl_verify($signedPayload, $signatureRaw, $credential->public_key_pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            throw new InvalidArgumentException('Passkey cryptographic signature verification failed.');
        }

        $storedCount = (int) $credential->sign_count;
        $incomingCount = $header['sign_count'];
        if (($storedCount > 0 || $incomingCount > 0) && $incomingCount <= $storedCount) {
            AuditLogService::log(
                action: 'passkey_clone_suspected',
                targetEntity: 'passkey_credentials',
                targetId: (string) $credential->id,
                details: "Passkey sign counter did not advance (stored={$storedCount}, incoming={$incomingCount}).",
                actor: $credential->user,
            );
            throw new InvalidArgumentException('Passkey counter check failed. Use another sign-in method and replace this passkey.');
        }

        $credential->forceFill([
            'sign_count' => $incomingCount,
            'last_used_at' => now(),
        ])->save();

        return [
            'user' => $credential->user,
            'credential' => $credential,
            'user_verified' => $header['user_verified'],
        ];
    }

    private function verifyClientData(string $clientDataRaw, string $expectedType, string $expectedChallenge, string $rpId): void
    {
        $decoded = json_decode($clientDataRaw, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Invalid WebAuthn clientDataJSON.');
        }

        if (($decoded['type'] ?? null) !== $expectedType) {
            throw new InvalidArgumentException('Unexpected WebAuthn ceremony type.');
        }

        $challenge = (string) ($decoded['challenge'] ?? '');
        if ($expectedChallenge === '' || ! hash_equals($expectedChallenge, $challenge)) {
            throw new InvalidArgumentException('WebAuthn challenge mismatch or expired ceremony.');
        }

        $origin = (string) ($decoded['origin'] ?? '');
        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $originScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        if ($originHost === '' || ($originHost !== $rpId && ! str_ends_with($originHost, '.'.$rpId))) {
            throw new InvalidArgumentException('WebAuthn origin does not match this relying party.');
        }
        if ($originScheme !== 'https' && ! in_array($originHost, ['localhost', '127.0.0.1'], true)) {
            throw new InvalidArgumentException('WebAuthn requires an HTTPS origin.');
        }
    }

    /**
     * @return array{flags: int, sign_count: int, user_verified: bool}
     */
    private function verifyAuthenticatorHeader(string $authData, string $rpId): array
    {
        if (strlen($authData) < 37) {
            throw new InvalidArgumentException('Authenticator data is truncated.');
        }

        $rpIdHash = substr($authData, 0, 32);
        if (! hash_equals(hash('sha256', $rpId, true), $rpIdHash)) {
            throw new InvalidArgumentException('Authenticator RP ID hash mismatch.');
        }

        $flags = ord($authData[32]);
        if (($flags & self::FLAG_USER_PRESENT) === 0) {
            throw new InvalidArgumentException('Authenticator did not confirm user presence.');
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = unpack('N', substr($authData, 33, 4));
        if ($unpacked === false) {
            throw new RuntimeException('Unable to read authenticator sign counter.');
        }

        return [
            'flags' => $flags,
            'sign_count' => (int) $unpacked[1],
            'user_verified' => ($flags & self::FLAG_USER_VERIFIED) !== 0,
        ];
    }

    /**
     * @return array{sign_count: int, public_key_pem: string, algorithm: int}
     */
    private function parseAttestedAuthData(string $authData, string $rpId, string $expectedCredIdRaw): array
    {
        $header = $this->verifyAuthenticatorHeader($authData, $rpId);
        if (($header['flags'] & self::FLAG_ATTESTED_CREDENTIAL_DATA) === 0 || strlen($authData) < 55) {
            throw new InvalidArgumentException('Authenticator data is missing attested credential data.');
        }

        /** @var array{1: int}|false $lenUnpacked */
        $lenUnpacked = unpack('n', substr($authData, 53, 2));
        if ($lenUnpacked === false) {
            throw new InvalidArgumentException('Invalid attested credential ID length.');
        }
        $credIdLen = (int) $lenUnpacked[1];
        if (strlen($authData) < 55 + $credIdLen + 1) {
            throw new InvalidArgumentException('Authenticator data ended before COSE public key.');
        }

        $credId = substr($authData, 55, $credIdLen);
        if (! hash_equals($expectedCredIdRaw, $credId)) {
            throw new InvalidArgumentException('Attested credential ID does not match response ID.');
        }

        $coseOffset = 55 + $credIdLen;
        $coseKey = self::decodeCbor($authData, $coseOffset);
        if (! is_array($coseKey)) {
            throw new InvalidArgumentException('Invalid COSE public key structure.');
        }

        [$pem, $alg] = self::coseKeyToPem($coseKey);

        return [
            'sign_count' => $header['sign_count'],
            'public_key_pem' => $pem,
            'algorithm' => $alg,
        ];
    }

    /**
     * Convert a COSE_Key map (EC2 P-256 alg -7 or RSA alg -257) into SubjectPublicKeyInfo PEM.
     *
     * @param  array<int|string, mixed>  $cose
     * @return array{0: string, 1: int}
     */
    public static function coseKeyToPem(array $cose): array
    {
        $kty = (int) ($cose[1] ?? 0);
        $alg = (int) ($cose[3] ?? 0);

        // EC2 (kty = 2), ES256 (alg = -7), P-256 (crv = 1)
        if ($kty === 2 && $alg === -7 && (int) ($cose[-1] ?? 0) === 1) {
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (! is_string($x) || ! is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new InvalidArgumentException('Invalid P-256 COSE coordinates.');
            }
            // RFC 5480 SubjectPublicKeyInfo prefix for uncompressed secp256r1 (prime256v1) point (65 bytes: 0x04 || X || Y)
            $spkiPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004');
            if ($spkiPrefix === false) {
                throw new RuntimeException('Failed to construct EC SPKI header.');
            }

            return [self::derToPem($spkiPrefix.$x.$y), -7];
        }

        // RSA (kty = 3), RS256 (alg = -257)
        if ($kty === 3 && $alg === -257) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (! is_string($n) || ! is_string($e) || $n === '' || $e === '') {
                throw new InvalidArgumentException('Invalid RSA COSE modulus or exponent.');
            }
            $rsaPublicKey = self::asn1Sequence(self::asn1Integer($n).self::asn1Integer($e));
            // rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
            $algIdentifier = hex2bin('300d06092a864886f70d0101010500');
            if ($algIdentifier === false) {
                throw new RuntimeException('Failed to construct RSA algorithm identifier.');
            }
            $bitString = "\x03".self::asn1Length(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;

            return [self::derToPem(self::asn1Sequence($algIdentifier.$bitString)), -257];
        }

        throw new InvalidArgumentException('Unsupported WebAuthn COSE key algorithm (expected ES256 or RS256).');
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = '';
        $temp = $length;
        while ($temp > 0) {
            $bytes = chr($temp & 0xFF).$bytes;
            $temp >>= 8;
        }

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private static function asn1Integer(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00".$trimmed;
        }

        return "\x02".self::asn1Length(strlen($trimmed)).$trimmed;
    }

    private static function asn1Sequence(string $contents): string
    {
        return "\x30".self::asn1Length(strlen($contents)).$contents;
    }

    /**
     * Minimal RFC 8949 CBOR decoder sufficient for WebAuthn attestationObject and COSE_Key payloads.
     */
    public static function decodeCbor(string $bytes, int &$offset): mixed
    {
        $len = strlen($bytes);
        if ($offset >= $len) {
            throw new InvalidArgumentException('Unexpected end of CBOR stream.');
        }

        $initial = ord($bytes[$offset++]);
        $major = $initial >> 5;
        $info = $initial & 0x1F;
        $argument = self::readCborArgument($bytes, $offset, $info);

        return match ($major) {
            0 => $argument,
            1 => -1 - $argument,
            2, 3 => self::readCborSlice($bytes, $offset, $argument),
            4 => self::readCborArray($bytes, $offset, $argument),
            5 => self::readCborMap($bytes, $offset, $argument),
            6 => self::decodeCbor($bytes, $offset),
            default => match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => $argument,
            },
        };
    }

    private static function readCborArgument(string $bytes, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }

        return match ($info) {
            24 => ord(self::readCborSlice($bytes, $offset, 1)),
            25 => (int) (unpack('n', self::readCborSlice($bytes, $offset, 2))[1] ?? 0),
            26 => (int) (unpack('N', self::readCborSlice($bytes, $offset, 4))[1] ?? 0),
            27 => (int) (unpack('J', self::readCborSlice($bytes, $offset, 8))[1] ?? 0),
            default => throw new InvalidArgumentException('Indefinite CBOR lengths are not supported in WebAuthn keys.'),
        };
    }

    private static function readCborSlice(string $bytes, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > strlen($bytes)) {
            throw new InvalidArgumentException('CBOR slice exceeds buffer length.');
        }
        $slice = substr($bytes, $offset, $length);
        $offset += $length;

        return $slice;
    }

    /**
     * @return list<mixed>
     */
    private static function readCborArray(string $bytes, int &$offset, int $count): array
    {
        if ($count > 1024) {
            throw new InvalidArgumentException('CBOR array exceeds safety limit.');
        }
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::decodeCbor($bytes, $offset);
        }

        return $items;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function readCborMap(string $bytes, int &$offset, int $count): array
    {
        if ($count > 1024) {
            throw new InvalidArgumentException('CBOR map exceeds safety limit.');
        }
        $map = [];
        for ($i = 0; $i < $count; $i++) {
            $key = self::decodeCbor($bytes, $offset);
            $val = self::decodeCbor($bytes, $offset);
            if (is_int($key) || is_string($key)) {
                $map[$key] = $val;
            }
        }

        return $map;
    }
}
