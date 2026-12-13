<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\PasskeyCredential;
use App\Models\SmsOtpCode;
use App\Models\User;
use App\Services\Auth\SmsOtpService;
use App\Services\Auth\WebAuthnService;
use App\Services\Notifications\WebPush\WebPushCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseThreePasskeysOtpAndSqlSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_es256_passkey_via_cbor_attestation_sign_in_detect_clones_and_revoke(): void
    {
        $user = User::factory()->create([
            'email' => 'passkey.fan@eventbite.test',
            'status' => 'active',
        ]);

        // 1. Request WebAuthn registration options while signed in.
        $optionsRes = $this->actingAs($user)
            ->postJson(route('settings.passkeys.options'))
            ->assertOk();

        $challenge = (string) $optionsRes->json('challenge');
        $rpId = (string) $optionsRes->json('rp.id');
        $this->assertNotEmpty($challenge);
        $this->assertNotEmpty($rpId);

        // 2. Generate a real P-256 (prime256v1 / ES256) keypair (Windows-safe without openssl.cnf) and encode COSE + CBOR attestationObject.
        $vapidPair = WebPushCrypto::generateVapidKeys();
        $publicPoint = WebPushCrypto::base64UrlDecode($vapidPair['public']);
        $privateScalar = WebPushCrypto::base64UrlDecode($vapidPair['private']);
        $ecKey = openssl_pkey_get_private(WebPushCrypto::privateKeyPem($privateScalar, $publicPoint));
        $this->assertNotFalse($ecKey);
        $x = substr($publicPoint, 1, 32);
        $y = substr($publicPoint, 33, 32);

        $rawCredId = random_bytes(24);
        $credentialId = WebAuthnService::base64UrlEncode($rawCredId);
        $cosePublicKey = $this->encodeCoseEc2PublicKey($x, $y);

        // AuthenticatorData: rpIdHash (32B) | flags (UP=0x01 | UV=0x04 | AT=0x40 = 0x45) | signCount=1 (4B) | AAGUID (16B) | credLen (2B) | credId | coseKey
        $authData = hash('sha256', $rpId, true)
            .chr(0x45)
            .pack('N', 1)
            .str_repeat("\x00", 16)
            .pack('n', strlen($rawCredId))
            .$rawCredId
            .$cosePublicKey;

        $attestationObject = $this->encodeCborAttestationObject($authData);
        $createClientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'http://'.$rpId,
        ], JSON_UNESCAPED_SLASHES);
        $this->assertIsString($createClientData);

        $storeRes = $this->actingAs($user)
            ->postJson(route('settings.passkeys.store'), [
                'credential_id' => $credentialId,
                'client_data_json' => WebAuthnService::base64UrlEncode($createClientData),
                'attestation_object' => WebAuthnService::base64UrlEncode($attestationObject),
                'name' => 'iPhone 17 Face ID',
                'transports' => ['internal', 'hybrid'],
            ])
            ->assertCreated();

        $passkeyId = (string) $storeRes->json('id');
        $this->assertDatabaseHas('passkey_credentials', [
            'id' => $passkeyId,
            'user_id' => $user->id,
            'name' => 'iPhone 17 Face ID',
            'sign_count' => 1,
        ]);

        // Settings page lists the registered passkey.
        $this->actingAs($user)
            ->get(route('settings.show'))
            ->assertOk()
            ->assertSee('iPhone 17 Face ID')
            ->assertSee('1 registered');

        // 3. Sign out and sign back in with the WebAuthn passkey assertion (signCount = 2).
        auth()->logout();

        $loginOptions = $this->postJson(route('passkey.login.options'), [
            'email' => $user->email,
        ])->assertOk();

        $loginChallenge = (string) $loginOptions->json('challenge');
        $this->assertSame($credentialId, $loginOptions->json('allowCredentials.0.id'));

        $getClientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $loginChallenge,
            'origin' => 'http://'.$rpId,
        ], JSON_UNESCAPED_SLASHES);
        $this->assertIsString($getClientData);

        $assertionAuthData = hash('sha256', $rpId, true).chr(0x05).pack('N', 2);
        $signedBytes = $assertionAuthData.hash('sha256', $getClientData, true);
        $signature = '';
        $this->assertTrue(openssl_sign($signedBytes, $signature, $ecKey, OPENSSL_ALGO_SHA256));

        $this->postJson(route('passkey.login.verify'), [
            'credential_id' => $credentialId,
            'client_data_json' => WebAuthnService::base64UrlEncode($getClientData),
            'authenticator_data' => WebAuthnService::base64UrlEncode($assertionAuthData),
            'signature' => WebAuthnService::base64UrlEncode($signature),
        ])->assertOk()->assertJsonStructure(['redirect']);

        $this->assertAuthenticatedAs($user);
        $this->assertSame(2, (int) PasskeyCredential::findOrFail($passkeyId)->sign_count);

        // 4. Clone / replay protection: non-advancing sign_count (2 <= 2) is rejected.
        auth()->logout();
        $replayOpts = $this->postJson(route('passkey.login.options'))->assertOk();
        $replayClientData = (string) json_encode([
            'type' => 'webauthn.get',
            'challenge' => (string) $replayOpts->json('challenge'),
            'origin' => 'http://'.$rpId,
        ], JSON_UNESCAPED_SLASHES);
        $staleAuthData = hash('sha256', $rpId, true).chr(0x05).pack('N', 2);
        $staleSig = '';
        openssl_sign($staleAuthData.hash('sha256', $replayClientData, true), $staleSig, $ecKey, OPENSSL_ALGO_SHA256);

        $this->postJson(route('passkey.login.verify'), [
            'credential_id' => $credentialId,
            'client_data_json' => WebAuthnService::base64UrlEncode($replayClientData),
            'authenticator_data' => WebAuthnService::base64UrlEncode($staleAuthData),
            'signature' => WebAuthnService::base64UrlEncode($staleSig),
        ])->assertStatus(422);
        $this->assertGuest();

        // 5. User can revoke the passkey from Settings.
        $this->actingAs($user)
            ->delete(route('settings.passkeys.destroy', $passkeyId))
            ->assertRedirect(route('settings.show').'#security');
        $this->assertDatabaseMissing('passkey_credentials', ['id' => $passkeyId]);
    }

    public function test_sms_six_digit_otp_signs_in_phone_first_user_and_burns_after_five_wrong_attempts(): void
    {
        config([
            'services.twilio.account_sid' => 'AC00000000000000000000000000000001',
            'services.twilio.auth_token' => 'test_token',
            'services.twilio.from' => '+13055550199',
        ]);

        $sentBodies = [];
        Http::fake(function ($request) use (&$sentBodies) {
            $sentBodies[] = (string) ($request['Body'] ?? '');

            return Http::response(['sid' => 'SM123456'], 201);
        });

        $user = User::factory()->create([
            'phone' => '(305) 555-0144',
            'phone_verified_at' => null,
            'status' => 'active',
        ]);

        $this->post(route('sms-otp.send'), ['phone' => '305-555-0144'])
            ->assertRedirect(route('sms-otp.verify.form'));

        $this->assertCount(1, $sentBodies);
        $this->assertMatchesRegularExpression('/\b(\d{6})\b/', $sentBodies[0], 'Expected a 6-digit SMS code.');
        preg_match('/\b(\d{6})\b/', $sentBodies[0], $m);
        $realCode = $m[1];

        // Verify valid code signs user in and marks phone verified.
        $this->post(route('sms-otp.verify'), [
            'phone' => '+13055550144',
            'code' => $realCode,
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->phone_verified_at);

        // Issue a fresh code and confirm 5 bad guesses permanently burn it.
        auth()->logout();
        $codeTwo = app(SmsOtpService::class)->sendLoginCode('+13055550144');
        $this->assertNotNull($codeTwo);
        $wrongCode = $codeTwo === '000000' ? '999999' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('sms-otp.verify'), [
                'phone' => '+13055550144',
                'code' => $wrongCode,
            ])->assertSessionHasErrors('code');
        }

        // Even the real code is now rejected because the OTP burned on the 5th miss.
        $this->post(route('sms-otp.verify'), [
            'phone' => '+13055550144',
            'code' => $codeTwo,
        ])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertNotNull(SmsOtpCode::where('user_id', $user->id)->latest()->firstOrFail()->consumed_at);
    }

    public function test_sql_indexed_price_filters_price_sorts_and_relevance_ranking_work_accurately(): void
    {
        $org = Organizer::create(['name' => 'Search Org', 'slug' => 'search-org', 'status' => 'active']);
        $base = [
            'organizer_id' => $org->id,
            'date_str' => 'Saturday, December 26, 2026',
            'time_str' => '5:00 PM - 11:00 PM',
            'event_date_iso' => now()->addDays(14)->toDateString(),
            'currency' => 'USD',
            'venue_name' => 'Wynwood Yard',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Search Org',
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addDays(12),
            'packaging_fee_jmd' => 0,
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
        ];

        $freeEvent = Event::allTenants()->create($base + [
            'slug' => 'community-block-cookout',
            'title' => 'Community Block Cookout',
            'description' => 'Live acoustic reggae vibes in the afternoon.',
            'ticket_tiers' => [
                ['id' => 'rsvp', 'name' => 'Free RSVP', 'price_usd' => 0, 'quantity_available' => 200],
            ],
        ]);

        $midEvent = Event::allTenants()->create($base + [
            'slug' => 'reggae-sunset-session',
            'title' => 'Reggae Sunset Session',
            'description' => 'Roots & dub selectors.',
            'ticket_tiers' => [
                ['id' => 'early', 'name' => 'Early Bird', 'price_usd' => 20, 'quantity_available' => 50],
                ['id' => 'vip', 'name' => 'VIP', 'price_usd' => 60, 'quantity_available' => 20],
            ],
        ]);

        $vipGala = Event::allTenants()->create($base + [
            'slug' => 'caribbean-chefs-gala',
            'title' => 'Caribbean Chefs Gala',
            'description' => 'Five-course tasting dinner.',
            'ticket_tiers' => [
                ['id' => 'table', 'name' => 'Chef Table', 'price_usd' => 120, 'quantity_available' => 30],
            ],
        ]);

        // Verify Event::saving synchronized min_ticket_price_minor, max_ticket_price_minor, and has_free_tier.
        $this->assertSame(0, $freeEvent->fresh()->min_ticket_price_minor);
        $this->assertTrue($freeEvent->fresh()->has_free_tier);
        $this->assertSame(2000, $midEvent->fresh()->min_ticket_price_minor);
        $this->assertSame(6000, $midEvent->fresh()->max_ticket_price_minor);
        $this->assertSame(12000, $vipGala->fresh()->min_ticket_price_minor);

        // SQL Free filter
        $this->get('/events?free=1')
            ->assertOk()
            ->assertSee('Community Block Cookout')
            ->assertDontSee('Reggae Sunset Session')
            ->assertDontSee('Caribbean Chefs Gala');

        // SQL Price range filter ($15 - $50)
        $this->get('/events?price_min=15&price_max=50')
            ->assertOk()
            ->assertSee('Reggae Sunset Session')
            ->assertDontSee('Community Block Cookout')
            ->assertDontSee('Caribbean Chefs Gala');

        // SQL Price descending sort puts $120 Gala ahead of $20 Reggae ahead of $0 Cookout
        $descHtml = (string) $this->get('/events?sort=price_desc')->assertOk()->getContent();
        $this->assertLessThan(
            strpos($descHtml, 'Reggae Sunset Session'),
            strpos($descHtml, 'Caribbean Chefs Gala')
        );

        // SQL Relevance sort ranks Title prefix match ("Reggae Sunset Session") above description-only match ("Community Block Cookout")
        $relHtml = (string) $this->get('/events?q=reggae&sort=relevance')->assertOk()->getContent();
        $this->assertLessThan(
            strpos($relHtml, 'Community Block Cookout'),
            strpos($relHtml, 'Reggae Sunset Session')
        );
    }

    public function test_all_bundled_sample_dish_photos_meet_1200w_enterprise_resolution_standard(): void
    {
        $undersized = [];
        foreach (glob(public_path('images/*.jpg')) ?: [] as $jpg) {
            $info = @getimagesize($jpg);
            if ($info === false || $info[0] < 1200) {
                $undersized[] = basename($jpg).' ('.($info ? "{$info[0]}x{$info[1]}" : 'unreadable').')';
            }
        }

        $this->assertSame([], $undersized, 'Every bundled dish JPEG should be at least 1200px wide: '.implode(', ', $undersized));
    }

    private function encodeCoseEc2PublicKey(string $x, string $y): string
    {
        // CBOR map of 5 pairs: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x (32B bstr), -3: y (32B bstr)}
        return "\xA5"
            ."\x01\x02"
            ."\x03\x26"
            ."\x20\x01"
            ."\x21\x58\x20".$x
            ."\x22\x58\x20".$y;
    }

    private function encodeCborAttestationObject(string $authData): string
    {
        // CBOR map of 2 pairs: {"fmt": "none", "authData": <bstr>}
        $len = strlen($authData);
        $bstrHeader = $len < 256
            ? "\x58".chr($len)
            : "\x59".pack('n', $len);

        return "\xA2"
            ."\x63fmt\x64none"
            ."\x68authData".$bstrHeader.$authData;
    }
}
