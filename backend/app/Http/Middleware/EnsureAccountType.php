<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\AccountType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only for a user who holds one of the given roles (a system administrator always passes).
 *
 * Refusals are answered the same way everywhere: an API or JSON request gets a 403 with error and message; a page
 * request in the host area is sent to the host application (the only way in for a non-host), and any other page
 * request gets the 403 error page.
 */
class EnsureAccountType
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'error' => 'Unauthenticated',
                'message' => 'Authentication required to access this resource.',
            ], 401);
        }

        if ($user->isSuspended()) {
            return $this->refuse($request, 'Account Suspended', 'Your account has been suspended. Please contact platform administration.');
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return $next($request);
        }

        $activeRole = $user->getActiveRole()->value;
        foreach ($roles as $requiredRole) {
            if ($activeRole === $requiredRole || $user->hasRole($requiredRole)) {
                return $next($request);
            }
        }

        if ($roles === [AccountType::EVENT_HOST->value]) {
            return $this->refuse($request, 'Forbidden', 'You must apply and be approved as an Event Host to use this.', route('host.apply'));
        }

        return $this->refuse($request, 'Forbidden', 'You do not have the required role permissions to access this area.');
    }

    /**
     * @param  string|null  $pageRedirect  where a page request is sent instead of the 403 page
     */
    private function refuse(Request $request, string $error, string $message, ?string $pageRedirect = null): Response
    {
        // The same rule the exception handler uses to choose JSON (bootstrap/app.php).
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['error' => $error, 'message' => $message], 403);
        }

        if ($pageRedirect !== null) {
            return redirect($pageRedirect)->with('error', $message);
        }

        abort(403, $message);
    }
}
