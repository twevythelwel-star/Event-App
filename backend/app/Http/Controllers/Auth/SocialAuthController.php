<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class SocialAuthController extends Controller
{
    /**
     * Redirect to the provider's consent screen.
     */
    public function redirect(string $provider): RedirectResponse
    {
        if (! SocialAuthService::providerEnabled($provider)) {
            return redirect()->route('login')->with('error', 'That sign-in option is not available right now.');
        }

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Apple posts its callback cross-site (response_mode=form_post), so the
     * browser leaves out the SameSite=Lax session cookie and the state check
     * would fail. Bounce the result back as a same-site GET to the normal
     * callback, which carries the session. Apple's one-time "user" field
     * (name and email) is dropped rather than put in a URL; the email comes
     * from the id_token.
     */
    public function appleFormPost(Request $request): RedirectResponse
    {
        $query = array_filter(
            $request->only(['code', 'state', 'error']),
            fn ($value) => is_string($value) && $value !== '' && strlen($value) <= 2048
        );

        return redirect()->to(route('social.callback', 'apple').($query !== [] ? '?'.http_build_query($query) : ''), 303);
    }

    /**
     * Provider callback: link or resolve the local account, then sign in.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        if (! SocialAuthService::providerEnabled($provider)) {
            return redirect()->route('login')->with('error', 'That sign-in option is not available right now.');
        }

        try {
            $socialUser = Socialite::driver($provider)->user();
        } catch (\Throwable $e) {
            Log::notice('auth.social_failed', ['provider' => $provider, 'error' => $e->getMessage()]);

            return redirect()->route('login')->with('error', 'Sign-in with '.ucfirst($provider).' could not be completed. Please try again.');
        }

        ['user' => $user, 'pending' => $pending] = SocialAuthService::resolve($socialUser, $provider);

        if ($user === null) {
            if ($pending !== null) {
                // New email: the register form still requires explicit policy
                // acceptances, so the verified profile waits in the session.
                $request->session()->put(SocialAuthService::pendingKey(), $pending);

                return redirect()->route('register')
                    ->with('status', 'Finish creating your account to continue with '.ucfirst($provider).'.');
            }

            return redirect()->route('login')->with('error', 'We could not verify an email address from '.ucfirst($provider).'. Please sign in with your password.');
        }

        if ($user->isSuspended() || $user->isDeactivated()) {
            return redirect()->route('login')->with('error', 'This account cannot sign in right now. Please contact support.');
        }

        // Same second-factor gate as password sign-in.
        if (app(TwoFactorService::class)->isEnrolled($user)) {
            $request->session()->put('two_factor.pending_user_id', $user->id);
            $request->session()->put('two_factor.remember', false);
            $request->session()->put('two_factor.redirect_route', SocialAuthService::completeLogin($user, $provider));

            return redirect()->route('two-factor.challenge');
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route(SocialAuthService::completeLogin($user, $provider)));
    }
}
