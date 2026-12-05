<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserIdentity;
use App\Services\AuthenticationService;
use App\Services\SocialAuthService;
use App\Services\SocialProviders\AppleProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/**
 * Passwordless email sign-in links and Google/Apple social sign-in.
 */
class SocialAndMagicLinkAuthTest extends TestCase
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

    private function socialUser(string $id, string $email, string $name = 'Social User'): SocialiteUser
    {
        $user = new SocialiteUser;
        $user->map([
            'id' => $id,
            'name' => $name,
            'email' => $email,
        ]);
        $user->setRaw(['id' => $id, 'name' => $name, 'email' => $email, 'email_verified' => true]);

        return $user;
    }

    // ---- Passwordless magic links -------------------------------------------------

    public function test_magic_link_is_emailed_and_signs_the_user_in_once(): void
    {
        Mail::fake();
        $user = $this->makeUser(['email' => 'member@example.test']);

        $this->post(route('magic-link.send'), ['email' => 'member@example.test'])
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('magic_login_tokens', ['email' => 'member@example.test']);

        // Issue a fresh token through the service to get the plain value (the DB stores only its hash).
        $token = AuthenticationService::createMagicLoginToken('member@example.test');
        $this->assertNotNull($token);

        $this->get(route('magic-login.verify', ['email' => 'member@example.test', 'token' => $token]))
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);

        // Single use: the same link now fails.
        auth()->logout();
        $this->get(route('magic-login.verify', ['email' => 'member@example.test', 'token' => $token]))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_magic_link_send_never_reveals_whether_an_account_exists(): void
    {
        Mail::fake();

        $this->post(route('magic-link.send'), ['email' => 'nobody@example.test'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('magic_login_tokens', ['email' => 'nobody@example.test']);
    }

    public function test_expired_magic_link_is_rejected(): void
    {
        $user = $this->makeUser(['email' => 'member@example.test']);
        $token = AuthenticationService::createMagicLoginToken('member@example.test');
        DB::table('magic_login_tokens')->where('email', 'member@example.test')
            ->update(['created_at' => now()->subMinutes(20)]);

        $this->get(route('magic-login.verify', ['email' => 'member@example.test', 'token' => $token]))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ---- Social sign-in -------------------------------------------------------------

    public function test_social_login_links_to_the_account_with_the_same_email(): void
    {
        config(['services.google.client_id' => 'gid', 'services.google.client_secret' => 'gsecret']);
        $user = $this->makeUser(['email' => 'member@example.test']);

        Socialite::shouldReceive('driver->user')->andReturn(
            $this->socialUser('google-123', 'member@example.test')
        );

        $this->get(route('social.callback', 'google'))->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('user_identities', [
            'user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'google-123',
        ]);
    }

    public function test_social_login_uses_an_existing_identity_even_if_email_changes(): void
    {
        config(['services.apple.client_id' => 'aid', 'services.apple.client_secret' => 'asecret']);
        $user = $this->makeUser(['email' => 'old@example.test']);
        UserIdentity::create([
            'user_id' => $user->id, 'provider' => 'apple', 'provider_id' => 'apple-9', 'email' => 'relay@privaterelay.appleid.com',
        ]);

        Socialite::shouldReceive('driver->user')->andReturn(
            $this->socialUser('apple-9', 'new@example.test')
        );

        $this->get(route('social.callback', 'apple'))->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_unknown_social_email_waits_for_registration_with_policy_acceptance(): void
    {
        config(['services.google.client_id' => 'gid', 'services.google.client_secret' => 'gsecret']);

        Socialite::shouldReceive('driver->user')->andReturn(
            $this->socialUser('google-999', 'newcomer@example.test', 'New Comer')
        );

        $response = $this->get(route('social.callback', 'google'));

        $response->assertRedirect(route('register'));
        $this->assertGuest();
        $this->assertSame([
            'provider' => 'google',
            'provider_id' => 'google-999',
            'email' => 'newcomer@example.test',
            'name' => 'New Comer',
        ], session(SocialAuthService::pendingKey()));
        $this->assertSame(0, UserIdentity::count());
    }

    public function test_social_provider_buttons_stay_hidden_until_configured(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null,
            'services.apple.client_id' => null, 'services.apple.client_secret' => null]);

        $this->get(route('login'))->assertOk()->assertDontSee('social.redirect');

        config(['services.google.client_id' => 'gid', 'services.google.client_secret' => 'gsecret']);
        $this->get(route('login'))->assertOk()->assertSee(route('social.redirect', 'google'));
    }

    public function test_unconfigured_provider_redirects_back_to_login(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);

        $this->get(route('social.redirect', 'google'))->assertRedirect(route('login'));
    }

    // ---- Sign in with Apple ---------------------------------------------------------

    /** An unsigned id_token carrying the given claims (the provider checks claims, not the signature). */
    private function appleIdToken(array $claims): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256', 'kid' => 'test']).'.'.$encode($claims).'.signature';
    }

    private function appleProviderReturning(string $idToken): AppleProvider
    {
        $request = Request::create('/login/apple/callback', 'GET', ['code' => 'auth-code', 'state' => 'state-1']);
        $request->setLaravelSession($session = app('session')->driver());
        $session->put('state', 'state-1');

        $provider = new AppleProvider($request, 'com.example.web', 'client-secret-jwt', 'https://app.test/login/apple/callback');
        $provider->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'at', 'id_token' => $idToken, 'expires_in' => 3600])),
        ]))]));

        return $provider;
    }

    public function test_apple_driver_is_registered_and_requests_a_form_post_callback(): void
    {
        config(['services.apple.client_id' => 'com.example.web', 'services.apple.client_secret' => 'secret-jwt']);

        $location = $this->get(route('social.redirect', 'apple'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize?', $location);
        $this->assertStringContainsString('response_mode=form_post', $location);
        $this->assertStringContainsString('scope=name+email', $location);
        $this->assertInstanceOf(AppleProvider::class, Socialite::driver('apple'));
    }

    public function test_apple_form_post_callback_returns_as_a_same_site_get_without_csrf(): void
    {
        $this->post(route('social.apple.form-post'), [
            'code' => 'auth-code', 'state' => 'state-1', 'user' => '{"email":"private@example.test"}',
        ])->assertStatus(303)
            ->assertRedirect(route('social.callback', 'apple').'?code=auth-code&state=state-1');
    }

    public function test_apple_identity_token_maps_the_user_and_parses_email_verified_strings(): void
    {
        $user = $this->appleProviderReturning($this->appleIdToken([
            'iss' => 'https://appleid.apple.com', 'aud' => 'com.example.web', 'exp' => time() + 600,
            'sub' => '001234.apple', 'email' => 'relay@privaterelay.appleid.com', 'email_verified' => 'false',
        ]))->user();

        $this->assertSame('001234.apple', $user->getId());
        $this->assertSame('relay@privaterelay.appleid.com', $user->getEmail());
        $this->assertFalse($user->getRaw()['email_verified']);
    }

    public function test_apple_identity_token_for_another_app_is_rejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        $this->appleProviderReturning($this->appleIdToken([
            'iss' => 'https://appleid.apple.com', 'aud' => 'com.someone.else', 'exp' => time() + 600,
            'sub' => '001234.apple', 'email' => 'person@example.test', 'email_verified' => true,
        ]))->user();
    }
}
