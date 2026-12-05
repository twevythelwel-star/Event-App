<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\UserIdentity;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

class SocialAuthController extends Controller
{
    /**
     * Redirect to the provider's consent screen.
     */
    public function redirect(Request $request, string $provider): SymfonyRedirect
    {
        if (! SocialAuthService::providerEnabled($provider)) {
            return redirect()->route('login')->with('error', 'That sign-in option is not available right now.');
        }

        // A guest starting sign-in must never inherit someone else's link intent.
        $request->session()->forget(SocialAuthService::linkIntentKey());

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Signed-in account linking (Settings → Sign-in methods): remember who asked,
     * then go through the provider's normal consent screen.
     */
    public function link(Request $request, string $provider): SymfonyRedirect
    {
        if (! SocialAuthService::providerEnabled($provider)) {
            return redirect()->to(route('settings.show').'#security')->with('error', 'That sign-in option is not available right now.');
        }

        $request->session()->put(SocialAuthService::linkIntentKey(), $request->user()->id);

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Remove a provider from the signed-in account. The password is required so a
     * hijacked session cannot quietly rearrange how the account can be entered, and
     * the password stays a working way in, so unlinking never locks anyone out.
     */
    public function unlink(Request $request, string $provider): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['current_password' => ['required', 'string']]);

        if (! Hash::check($data['current_password'], (string) $user->password)) {
            return redirect()->to(route('settings.show').'#security')
                ->withErrors(['unlink_password' => 'Your password is not correct.']);
        }

        $removed = SocialAuthService::unlink($user, $provider);

        return redirect()->to(route('settings.show').'#security')->with('status', $removed
            ? SocialAuthService::label($provider).' sign-in was removed.'
            : SocialAuthService::label($provider).' was not linked to your account.');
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
     * Provider callback: link to the signed-in account that asked for it, or
     * resolve the local account and sign in.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $linkUserId = $request->session()->pull(SocialAuthService::linkIntentKey());

        if (! SocialAuthService::providerEnabled($provider)) {
            return redirect()->route('login')->with('error', 'That sign-in option is not available right now.');
        }

        if ($request->user() !== null && $linkUserId !== $request->user()->id) {
            // Already signed in and nobody asked to link: nothing to do.
            return redirect()->to(route('settings.show').'#security');
        }

        try {
            $socialUser = Socialite::driver($provider)->user();
        } catch (\Throwable $e) {
            Log::notice('auth.social_failed', ['provider' => $provider, 'error' => $e->getMessage()]);

            return redirect()->route($request->user() ? 'settings.show' : 'login')
                ->with('error', 'Sign-in with '.SocialAuthService::label($provider).' could not be completed. Please try again.');
        }

        if ($request->user() !== null) {
            return $this->linkToSignedInUser($request, $provider, $socialUser);
        }

        ['user' => $user, 'pending' => $pending, 'link' => $link] = SocialAuthService::resolve($socialUser, $provider);

        if ($user === null) {
            if ($pending !== null) {
                // New email: the register form still requires explicit policy
                // acceptances, so the verified profile waits in the session.
                $request->session()->put(SocialAuthService::pendingKey(), $pending);

                return redirect()->route('register')
                    ->with('status', 'Finish creating your account to continue with '.SocialAuthService::label($provider).'.');
            }

            return redirect()->route('login')->with('error', 'We could not verify an email address from '.SocialAuthService::label($provider).'. Please sign in with your password.');
        }

        if ($user->isSuspended() || $user->isDeactivated()) {
            return redirect()->route('login')->with('error', 'This account cannot sign in right now. Please contact support.');
        }

        // Same second-factor gate as password sign-in; a new link waits for the code too.
        $twoFactor = app(TwoFactorService::class);
        if ($twoFactor->isEnrolled($user)) {
            $twoFactor->beginChallenge($request, $user, false, SocialAuthService::dashboardRouteFor($user), $link);

            return redirect()->route('two-factor.challenge');
        }

        auth()->login($user);
        $request->session()->regenerate();
        if ($link !== null) {
            SocialAuthService::applyLink($user, $link);
        }

        return redirect()->intended(route(SocialAuthService::completeLogin($user, SocialAuthService::label($provider))));
    }

    private function linkToSignedInUser(Request $request, string $provider, SocialiteUser $socialUser): RedirectResponse
    {
        $providerId = (string) $socialUser->getId();
        $email = $socialUser->getEmail();
        $user = $request->user();
        $label = SocialAuthService::label($provider);
        $owner = UserIdentity::where('provider', $provider)->where('provider_id', $providerId)->value('user_id');

        if ($owner !== null && (int) $owner !== (int) $user->id) {
            return redirect()->to(route('settings.show').'#security')
                ->with('error', "That {$label} account is already linked to a different EventBite account.");
        }
        if (UserIdentity::where('user_id', $user->id)->where('provider', $provider)->where('provider_id', '!=', $providerId)->exists()) {
            return redirect()->to(route('settings.show').'#security')
                ->with('error', "A different {$label} account is already linked. Remove it first.");
        }

        SocialAuthService::applyLink($user, [
            'provider' => $provider,
            'provider_id' => $providerId,
            'email' => $email !== null ? strtolower(trim((string) $email)) : null,
            'email_verified' => SocialAuthService::emailIsVerified($socialUser),
        ]);

        return redirect()->to(route('settings.show').'#security')->with('status', "{$label} sign-in is linked to your account.");
    }
}
