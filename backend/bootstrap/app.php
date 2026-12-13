<?php

use App\Http\Middleware\CaptureAttribution;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureAccountType;
use App\Http\Middleware\EnsureEventOpenForPurchases;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\EnsureTwoFactorEnrolled;
use App\Http\Middleware\LogSlowRequests;
use App\Http\Middleware\ProhibitedActionGuard;
use App\Http\Middleware\RequireActiveWorkerAssignment;
use App\Http\Middleware\RequirePolicyAcknowledgement;
use App\Http\Middleware\RequireWorkerPermission;
use App\Http\Middleware\RouteAwareThrottleRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Apple Wallet's web service: device calls, outside the web group (no session or CSRF).
        then: function (): void {
            Route::middleware([])->group(base_path('routes/wallet.php'));
            // Organizer REST API: API-key authenticated, outside the web group (no session or CSRF).
            Route::middleware([])->group(base_path('routes/organizer-api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a load balancer that terminates TLS (Laravel Cloud), trust its X-Forwarded-* headers so HTTPS,
        // secure cookies and the visitor IP are seen correctly. Which proxies: config security.trusted_proxies
        // (TRUSTED_PROXIES), applied in AppServiceProvider once config is loaded.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->web(append: [SecurityHeaders::class, CaptureAttribution::class]);
        $middleware->append(LogSlowRequests::class);
        // Material policy changes are acknowledged at the next interaction; restricted actions wait until they are.
        $middleware->web(append: RequirePolicyAcknowledgement::class);
        $middleware->alias([
            'throttle' => RouteAwareThrottleRequests::class,
            'active' => EnsureAccountActive::class,
            'account.type' => EnsureAccountType::class,
            'tenant' => EnsureTenantAccess::class,
            'worker.active' => RequireActiveWorkerAssignment::class,
            'worker.permission' => RequireWorkerPermission::class,
            'worker.prohibited' => ProhibitedActionGuard::class,
            'two-factor.enrolled' => EnsureTwoFactorEnrolled::class,
            'event.purchasable' => EnsureEventOpenForPurchases::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $exception): void {
            if (app()->environment('production')) {
                // Best effort: an unreachable alert webhook must not replace the original exception.
                try {
                    Log::channel('slack')->error('application.exception', [
                        'exception_type' => $exception::class,
                        'path' => app()->runningInConsole() ? 'console' : request()->path(),
                        'request_id' => app()->runningInConsole() ? null : request()->header('X-Request-ID'),
                    ]);
                } catch (Throwable) {
                    // The exception itself is still written to the daily log by the default reporter.
                }
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Never put typed passwords back into the session after a validation error.
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'new_password', 'new_password_confirmation']);
    })->create();
