<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\SecurityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Services\AuthenticationService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use App\Support\IntendedDestination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Show registration form.
     */
    public function showRegisterForm(): View
    {
        return view('auth.register');
    }

    /**
     * Handle incoming user registration.
     */
    public function register(RegisterRequest $request): RedirectResponse
    {
        try {
            $result = AuthenticationService::register($request->validated());

            // A verified social profile waiting in the session links to the
            // new account now that explicit policy acceptances are recorded.
            $pendingSocial = $request->session()->pull(SocialAuthService::pendingKey());
            if (is_array($pendingSocial)) {
                SocialAuthService::attachPending($result['user'], $pendingSocial);
            }

            // Authenticate user session
            if (function_exists('auth') && auth()->guard()) {
                auth()->login($result['user']);
                $request->session()->regenerate();
            }

            return redirect()
                ->route($result['redirect_route'])
                ->with('status', $result['message']);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput($request->except('password', 'password_confirmation'))
                ->withErrors(['registration' => $e->getMessage()]);
        } catch (SecurityException $e) {
            return back()->withInput($request->except('password', 'password_confirmation'))
                ->withErrors(['security' => 'Registration violation: '.$e->getMessage()]);
        }
    }

    /**
     * Show sign-in form.
     */
    public function showLoginForm(): View
    {
        return view('auth.login');
    }

    /**
     * Handle incoming sign-in request.
     */
    public function login(LoginRequest $request): RedirectResponse
    {
        $credentials = $request->validated();
        $remember = ! empty($credentials['remember']);

        $result = AuthenticationService::login(
            $credentials['email'],
            $credentials['password'],
            $remember
        );

        if (! $result['success']) {
            Log::notice('auth.login_failed', [
                'email_hash' => hash('sha256', strtolower(trim((string) $credentials['email']))),
                'ip' => $request->ip(),
            ]);

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => $result['error']]);
        }

        // Accounts with authenticator-app 2FA get a second step before full login: the user id
        // waits in the session (never authenticated) until the code verifies on /two-factor.
        if (app(TwoFactorService::class)->isEnrolled($result['user'])) {
            app(TwoFactorService::class)->beginChallenge($request, $result['user'], $remember, $result['redirect_route']);

            return redirect()->route('two-factor.challenge');
        }

        // Authenticate user session in Laravel guard
        if (function_exists('auth') && auth()->guard()) {
            auth()->login($result['user'], $remember);
            $request->session()->regenerate();
        }

        return IntendedDestination::redirect($request, $result['user'], route($result['redirect_route']));
    }

    /**
     * Secure sign-out with session invalidation.
     */
    public function logout(Request $request): RedirectResponse
    {
        if (function_exists('auth') && auth()->guard()) {
            auth()->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been signed out successfully.');
    }
}
