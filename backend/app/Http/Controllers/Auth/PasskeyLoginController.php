<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasskeyLoginOptionsRequest;
use App\Http\Requests\Auth\VerifyPasskeyLoginRequest;
use App\Services\Auth\WebAuthnService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * WebAuthn Passkey (Face ID, Touch ID, Windows Hello, hardware key) sign-in endpoints.
 */
class PasskeyLoginController extends Controller
{
    private const SESSION_CHALLENGE_KEY = 'webauthn.login.challenge';

    private const SESSION_EXPIRES_KEY = 'webauthn.login.expires_at';

    public function options(PasskeyLoginOptionsRequest $request, WebAuthnService $webAuthn): JsonResponse
    {
        $rpId = WebAuthnService::rpIdFromHost($request->getHost());
        $email = $request->validated('email');
        $options = $webAuthn->authenticationOptions(is_string($email) ? $email : null, $rpId);

        $request->session()->put(self::SESSION_CHALLENGE_KEY, $options['challenge']);
        $request->session()->put(self::SESSION_EXPIRES_KEY, now()->addMinutes(5)->getTimestamp());

        return response()->json($options['publicKey']);
    }

    public function verify(
        VerifyPasskeyLoginRequest $request,
        WebAuthnService $webAuthn,
        TwoFactorService $twoFactor,
    ): JsonResponse {
        $challenge = (string) $request->session()->pull(self::SESSION_CHALLENGE_KEY, '');
        $expiresAt = (int) $request->session()->pull(self::SESSION_EXPIRES_KEY, 0);

        if ($challenge === '' || $expiresAt < now()->getTimestamp()) {
            return response()->json([
                'error' => 'Passkey sign-in request expired. Tap Sign in with a passkey to try again.',
            ], 422);
        }

        $rpId = WebAuthnService::rpIdFromHost($request->getHost());
        /** @var array{credential_id: string, client_data_json: string, authenticator_data: string, signature: string} $validated */
        $validated = $request->validated();

        try {
            $verified = $webAuthn->verifyAuthentication($challenge, $rpId, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $user = $verified['user'];

        // If the account has TOTP 2FA enrolled and the authenticator did not perform biometric/PIN UV,
        // require the TOTP second step; UV-verified FIDO2 passkeys already prove possession + biometric/PIN.
        if ($twoFactor->isEnrolled($user) && ! $verified['user_verified']) {
            $twoFactor->beginChallenge($request, $user, false, SocialAuthService::dashboardRouteFor($user));

            return response()->json([
                'redirect' => route('two-factor.challenge'),
            ]);
        }

        auth()->login($user);
        $request->session()->regenerate();
        $destination = $request->session()->pull('url.intended', route(SocialAuthService::completeLogin($user, 'passkey')));

        return response()->json([
            'redirect' => is_string($destination) ? $destination : route('attendee.dashboard'),
        ]);
    }
}
