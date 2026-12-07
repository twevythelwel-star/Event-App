<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AccountType;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where a user goes after signing in (password or two-factor): the page they were trying to reach, unless it lies
 * in an area their roles do not open, in which case their own dashboard (an attendee is never bounced into /admin).
 */
final class IntendedDestination
{
    public static function redirect(Request $request, User $user, string $defaultUrl): RedirectResponse
    {
        $intended = $request->session()->get('url.intended');
        if (is_string($intended) && ! self::allows($user, $intended)) {
            $request->session()->forget('url.intended');

            return redirect()->to($defaultUrl);
        }

        return redirect()->intended($defaultUrl);
    }

    /** Whether $user's roles open every role-restricted area $url names. */
    public static function allows(User $user, string $url): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        return ! str_contains($url, '/system-admin/')
            && (! str_contains($url, '/admin/') || $user->hasRole(AccountType::ADMINISTRATOR))
            && (! str_contains($url, '/host/') || $user->hasRole(AccountType::EVENT_HOST));
    }
}
