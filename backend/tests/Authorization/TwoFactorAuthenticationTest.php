<?php

namespace Tests\Authorization;

use App\Models\SystemPlatformSetting;
use App\Models\User;
use App\Models\UserRole;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Test User',
            'email' => uniqid('user').'@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ], $attributes));
    }

    private function enrolledUser(array $attributes = []): User
    {
        $user = $this->makeUser($attributes);
        $user->forceFill([
            'two_factor_secret' => app(TwoFactorService::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function adminUser(bool $system = false): User
    {
        $user = $this->makeUser(['is_system_admin' => $system]);
        UserRole::create([
            'user_id' => $user->id,
            'role' => $system ? 'system_admin' : 'admin',
            'is_active' => true,
            'assigned_at' => now(),
        ]);

        return $user;
    }

    /** Computes the current TOTP for a base32 secret via the service's RFC 6238 core. */
    private function totpCode(string $base32Secret, ?int $counter = null): string
    {
        $service = app(TwoFactorService::class);
        $key = TwoFactorService::base32Decode($base32Secret);
        $this->assertNotNull($key);
        $counter ??= intdiv(time(), 30);
        $method = new ReflectionMethod($service, 'totp');
        $method->setAccessible(true);

        return $method->invoke($service, $key, $counter);
    }

    public function test_totp_matches_rfc6238_test_vector(): void
    {
        // RFC 6238 Appendix B: secret "12345678901234567890" (ASCII), T=59s -> counter 1 -> 287082.
        $service = app(TwoFactorService::class);
        $method = new ReflectionMethod($service, 'totp');
        $method->setAccessible(true);

        $this->assertSame('287082', $method->invoke($service, '12345678901234567890', 1));
    }

    public function test_service_rejects_malformed_codes_and_secrets(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();

        $this->assertFalse($service->verify($secret, ''));
        $this->assertFalse($service->verify($secret, '12345'));
        $this->assertFalse($service->verify($secret, 'abcdef'));
        $this->assertFalse($service->verify('!!!', '123456'));
        $this->assertFalse($service->verify($secret, '000000'));
    }

    public function test_enrollment_setup_shows_qr_and_pending_secret(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->get(route('two-factor.setup'));

        $response->assertOk();
        $this->assertNotNull(session('two_factor.setup_secret'));
        $response->assertSee('<svg', false);
        $response->assertSee(session('two_factor.setup_secret'), false);
    }

    public function test_enrollment_confirm_stores_secret_and_timestamp(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('two-factor.setup'));
        $secret = session('two_factor.setup_secret');
        $this->assertNotNull($secret);

        $this->post(route('two-factor.confirm'), ['code' => $this->totpCode($secret)])
            ->assertRedirect(route('two-factor.setup'))
            ->assertSessionHas('two_factor_new_recovery_codes');

        $user->refresh();
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertNull(session('two_factor.setup_secret'));
        $this->assertSame(10, app(TwoFactorService::class)->remainingRecoveryCodes($user));
    }

    public function test_recovery_codes_are_shown_once_and_stored_only_as_hashes(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get(route('two-factor.setup'));
        $this->post(route('two-factor.confirm'), ['code' => $this->totpCode(session('two_factor.setup_secret'))]);
        $codes = session('two_factor_new_recovery_codes');

        $this->get(route('two-factor.setup'))->assertOk()->assertSee($codes[0])->assertSee('10 of 10 unused');
        $this->get(route('two-factor.setup'))->assertOk()->assertDontSee($codes[0]);

        $raw = (string) DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
        $this->assertStringNotContainsString($codes[0], $raw);
        $this->assertStringNotContainsString(hash('sha256', $codes[0]), $raw);
    }

    public function test_a_recovery_code_signs_in_once_and_is_then_spent(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);
        $codes = app(TwoFactorService::class)->generateRecoveryCodes($user);

        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        $this->post('/two-factor', ['code' => strtoupper($codes[3])])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(9, app(TwoFactorService::class)->remainingRecoveryCodes($user->fresh()));

        auth()->logout();
        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        $this->post('/two-factor', ['code' => $codes[3]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_regenerating_recovery_codes_needs_the_password_and_cancels_old_codes(): void
    {
        $user = $this->enrolledUser();
        $old = app(TwoFactorService::class)->generateRecoveryCodes($user);

        $this->actingAs($user)->post(route('two-factor.recovery-codes'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(10, app(TwoFactorService::class)->remainingRecoveryCodes($user->fresh()));

        $this->post(route('two-factor.recovery-codes'), ['current_password' => 'password'])
            ->assertRedirect(route('two-factor.setup'))
            ->assertSessionHas('two_factor_new_recovery_codes');
        $this->assertFalse(app(TwoFactorService::class)->verifyForUser($user->fresh(), $old[0]));
    }

    public function test_an_authenticator_code_cannot_be_replayed(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);
        $code = $this->totpCode($user->two_factor_secret);

        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        $this->post('/two-factor', ['code' => $code])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        auth()->logout();
        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        $this->post('/two-factor', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_pending_challenge_expires_and_too_many_wrong_codes_end_it(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);

        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        $this->travel(11)->minutes();
        $this->post('/two-factor', ['code' => $this->totpCode($user->two_factor_secret)])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(session('two_factor.pending_user_id'));
        $this->travelBack();

        $this->post('/login', ['email' => 'enrolled@example.test', 'password' => 'password']);
        for ($attempt = 1; $attempt < TwoFactorService::MAX_CHALLENGE_FAILURES; $attempt++) {
            $this->post('/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        }
        $this->post('/two-factor', ['code' => '000000'])->assertRedirect(route('login'));
        $this->assertNull(session('two_factor.pending_user_id'));
        $this->post('/two-factor', ['code' => $this->totpCode($user->two_factor_secret)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_enrollment_confirm_rejects_wrong_code(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('two-factor.setup'));
        $secret = session('two_factor.setup_secret');

        $wrong = $this->totpCode($secret);
        $wrong = $wrong === '000000' ? '000001' : '000000';

        $this->post(route('two-factor.confirm'), ['code' => $wrong])
            ->assertSessionHasErrors('code');

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNotNull(session('two_factor.setup_secret'));
    }

    public function test_enrollment_confirm_requires_pending_secret(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->post(route('two-factor.confirm'), ['code' => '123456'])
            ->assertNotFound();

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
    }

    public function test_login_with_2fa_redirects_to_challenge_without_authenticating(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);

        $response = $this->post('/login', [
            'email' => 'enrolled@example.test',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->assertEquals($user->id, session('two_factor.pending_user_id'));
    }

    public function test_challenge_verifies_code_and_completes_login(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);

        $this->post('/login', [
            'email' => 'enrolled@example.test',
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->post('/two-factor', ['code' => $this->totpCode($user->two_factor_secret)])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('two_factor.pending_user_id'));
    }

    public function test_challenge_rejects_wrong_code_and_stays_pending(): void
    {
        $user = $this->enrolledUser(['email' => 'enrolled@example.test']);

        $this->post('/login', [
            'email' => 'enrolled@example.test',
            'password' => 'password',
        ]);

        $this->post('/two-factor', ['code' => '999999'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertEquals($user->id, session('two_factor.pending_user_id'));
    }

    public function test_challenge_without_pending_login_redirects_to_login(): void
    {
        $this->get(route('two-factor.challenge'))
            ->assertRedirect(route('login'));
    }

    public function test_api_session_login_rejects_enrolled_user(): void
    {
        $this->enrolledUser(['email' => 'enrolled-api@example.test']);

        $this->postJson('/api/v1/session', [
            'email' => 'enrolled-api@example.test',
            'password' => 'password',
        ])->assertStatus(403)
            ->assertJsonPath('two_factor_required', true);
    }

    public function test_api_session_login_allows_unenrolled_user(): void
    {
        $user = $this->makeUser(['email' => 'plain@example.test']);

        $this->postJson('/api/v1/session', [
            'email' => 'plain@example.test',
            'password' => 'password',
        ])->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_unenrolled_admin_redirected_to_setup_when_2fa_mandatory(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);
        $admin = $this->adminUser();

        $this->actingAs($admin)
            ->get('/admin/console')
            ->assertRedirect(route('two-factor.setup'));
    }

    public function test_enrolled_admin_passes_mandatory_2fa_gate(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);
        $admin = $this->enrollTwoFactor($this->adminUser());

        $this->actingAs($admin)
            ->get('/admin/console')
            ->assertOk();
    }

    public function test_unenrolled_system_admin_redirected_to_setup_when_2fa_mandatory(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);
        $admin = $this->adminUser(system: true);

        $this->actingAs($admin)
            ->get('/admin/console')
            ->assertRedirect(route('two-factor.setup'));
    }

    public function test_unenrolled_admin_unaffected_when_setting_disabled(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => false]);
        $admin = $this->adminUser();

        $this->actingAs($admin)
            ->get('/admin/console')
            ->assertOk();
    }

    public function test_unenrolled_admin_reaches_console_when_enforcement_is_switched_off(): void
    {
        config(['security.enforce_admin_two_factor' => false]);
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);

        foreach ([$this->adminUser(), $this->adminUser(system: true)] as $admin) {
            $this->actingAs($admin)
                ->get('/admin/console')
                ->assertOk();
        }
    }

    public function test_admin_two_factor_enforcement_is_on_when_nothing_turns_it_off(): void
    {
        $variable = 'SECURITY_ENFORCE_ADMIN_TWO_FACTOR';
        $saved = [$_ENV[$variable] ?? null, $_SERVER[$variable] ?? null, getenv($variable)];
        unset($_ENV[$variable], $_SERVER[$variable]);
        putenv($variable);

        try {
            $security = require base_path('config/security.php');
        } finally {
            [$_ENV[$variable], $_SERVER[$variable]] = [$saved[0], $saved[1]];
            putenv($variable.'='.$saved[2]);
        }

        $this->assertTrue($security['enforce_admin_two_factor']);
    }

    public function test_unenrolled_attendee_unaffected_by_mandatory_admin_2fa(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);
        $user = $this->makeUser();

        $this->actingAs($user)
            ->get(route('attendee.dashboard'))
            ->assertOk();
    }

    public function test_unenrolled_admin_gets_json_403_on_api_request(): void
    {
        SystemPlatformSetting::create(['mandatory_2fa_for_admins' => true]);
        $admin = $this->adminUser();

        $this->actingAs($admin)
            ->getJson('/admin/console')
            ->assertStatus(403)
            ->assertJsonPath('two_factor_enrollment_required', true);
    }

    public function test_disable_requires_password(): void
    {
        $user = $this->enrolledUser();

        $this->actingAs($user)
            ->delete(route('two-factor.disable'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');

        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertNotNull($user->two_factor_confirmed_at);
    }

    public function test_disable_with_password_clears_enrollment(): void
    {
        $user = $this->enrolledUser();

        $this->actingAs($user)
            ->delete(route('two-factor.disable'), ['current_password' => 'password'])
            ->assertRedirect(route('settings.show'));

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
    }

    public function test_settings_page_shows_enrollment_state(): void
    {
        $plain = $this->makeUser();
        $this->actingAs($plain)
            ->get(route('settings.show'))
            ->assertOk()
            ->assertSee('Two-factor');

        $enrolled = $this->enrolledUser();
        $this->actingAs($enrolled)
            ->get(route('settings.show'))
            ->assertOk()
            ->assertSee('Manage two-factor sign-in');
    }
}
