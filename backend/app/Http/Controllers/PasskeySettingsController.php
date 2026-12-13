<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Auth\StorePasskeyRequest;
use App\Models\PasskeyCredential;
use App\Services\AuditLogService;
use App\Services\Auth\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Settings → Security: register and revoke WebAuthn Passkeys for the signed-in account.
 */
class PasskeySettingsController extends Controller
{
    private const SESSION_CHALLENGE_KEY = 'webauthn.register.challenge';

    private const SESSION_EXPIRES_KEY = 'webauthn.register.expires_at';

    public function options(Request $request, WebAuthnService $webAuthn): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $rpId = WebAuthnService::rpIdFromHost($request->getHost());
        $options = $webAuthn->registrationOptions($user, $rpId);

        $request->session()->put(self::SESSION_CHALLENGE_KEY, $options['challenge']);
        $request->session()->put(self::SESSION_EXPIRES_KEY, now()->addMinutes(5)->getTimestamp());

        return response()->json($options['publicKey']);
    }

    public function store(StorePasskeyRequest $request, WebAuthnService $webAuthn): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $challenge = (string) $request->session()->pull(self::SESSION_CHALLENGE_KEY, '');
        $expiresAt = (int) $request->session()->pull(self::SESSION_EXPIRES_KEY, 0);

        if ($challenge === '' || $expiresAt < now()->getTimestamp()) {
            return response()->json([
                'error' => 'Passkey setup timed out. Click Add a passkey again.',
            ], 422);
        }

        $rpId = WebAuthnService::rpIdFromHost($request->getHost());
        /** @var array{credential_id: string, client_data_json: string, attestation_object?: string|null, authenticator_data?: string|null, public_key_spki?: string|null, algorithm?: int|null, name?: string|null, transports?: list<string>|null} $validated */
        $validated = $request->validated();

        try {
            $credential = $webAuthn->verifyRegistration($user, $challenge, $rpId, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $credential->id,
            'name' => $credential->name,
            'redirect' => route('settings.show').'#security',
        ], 201);
    }

    public function destroy(Request $request, PasskeyCredential $passkey): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null || (int) $passkey->user_id !== (int) $user->id, 404);

        $label = $passkey->name;
        $passkeyId = (string) $passkey->id;
        $passkey->delete();

        AuditLogService::log(
            action: 'passkey_revoked',
            targetEntity: 'passkey_credentials',
            targetId: $passkeyId,
            details: "User removed passkey '{$label}'.",
            actor: $user,
        );

        return redirect(route('settings.show').'#security')
            ->with('status', "Passkey '{$label}' was removed.");
    }
}
