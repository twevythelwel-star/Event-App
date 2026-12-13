<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\AccountType;
use App\Models\SystemPlatformSetting;
use App\Services\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the platform setting mandatory_2fa_for_admins is on, administrators and
 * system administrators must complete authenticator-app enrollment before they can
 * reach admin surfaces. Attendees and hosts are unaffected — 2FA stays optional
 * for them (they can still enroll voluntarily in Settings). The config setting
 * security.enforce_admin_two_factor switches the gate off for local demo sign-in.
 */
class EnsureTwoFactorEnrolled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $mandatory = config('security.enforce_admin_two_factor')
            && (bool) (SystemPlatformSetting::first()?->mandatory_2fa_for_admins);
        $isAdmin = $user->hasRole(AccountType::ADMINISTRATOR) || $user->hasRole(AccountType::SYSTEM_ADMIN);

        if (! $mandatory || ! $isAdmin) {
            return $next($request);
        }

        if (app(TwoFactorService::class)->isEnrolled($user)) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'message' => 'Two-factor enrollment is required for administrator accounts.',
                'two_factor_enrollment_required' => true,
            ], 403);
        }

        return redirect()->route('two-factor.setup')
            ->with('warning', 'Administrator accounts must enable two-factor sign-in before continuing.');
    }
}
