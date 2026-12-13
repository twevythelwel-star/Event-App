<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Controllers\Auth\PasskeyLoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\SmsOtpController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\TwoFactorController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| Sign-in, registration and password recovery for guests, and social sign-in callbacks.
*/

// Public Guest Routes (Rate-limited against automated abuse)
Route::middleware(['guest'])->group(function () {
    Route::get('/register', [AuthController::class, 'showRegisterForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');

    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Passwordless sign-in: email a single-use link, then consume it.
    Route::post('/login/magic-link', [MagicLinkController::class, 'send'])->name('magic-link.send')->middleware('throttle:5,1');
    // The emailed link opens a confirm page (scanner-safe); only the POST spends the token.
    Route::get('/login/magic-link/verify', [MagicLinkController::class, 'confirm'])->name('magic-login.verify')->middleware('throttle:20,1');
    Route::post('/login/magic-link/verify', [MagicLinkController::class, 'verify'])->name('magic-login.consume')->middleware('throttle:10,1');

    // Passwordless SMS 6-digit OTP sign-in.
    Route::post('/login/sms-otp/send', [SmsOtpController::class, 'send'])->name('sms-otp.send')->middleware('throttle:5,1');
    Route::get('/login/sms-otp/verify', [SmsOtpController::class, 'showVerifyForm'])->name('sms-otp.verify.form')->middleware('throttle:20,1');
    Route::post('/login/sms-otp/verify', [SmsOtpController::class, 'verify'])->name('sms-otp.verify')->middleware('throttle:10,1');

    // WebAuthn Passkey (Face ID / Touch ID / Security Key) sign-in.
    Route::post('/login/passkey/options', [PasskeyLoginController::class, 'options'])->name('passkey.login.options')->middleware('throttle:20,1');
    Route::post('/login/passkey/verify', [PasskeyLoginController::class, 'verify'])->name('passkey.login.verify')->middleware('throttle:15,1');

    // Social sign-in (Google/Apple) — enabled per-provider via services.* config.
    Route::get('/login/{provider}', [SocialAuthController::class, 'redirect'])->name('social.redirect')->whereIn('provider', ['google', 'apple'])->middleware('throttle:20,1');

    Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->name('password.email')->middleware('throttle:3,1');

    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->name('password.update');

    // Second sign-in step for accounts with authenticator-app 2FA enabled. The pending
    // user id lives only in the session until the code verifies - never authenticated early.
    Route::get('/two-factor', [TwoFactorController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'verifyChallenge'])->name('two-factor.verify')->middleware('throttle:10,1');
});

// Social callbacks serve both guests signing in and signed-in users linking a provider from Settings.
Route::get('/login/{provider}/callback', [SocialAuthController::class, 'callback'])->name('social.callback')->whereIn('provider', ['google', 'apple'])->middleware('throttle:20,1');
// Apple posts its callback (form_post) from appleid.apple.com, which cannot carry a CSRF token.
Route::post('/login/apple/callback', [SocialAuthController::class, 'appleFormPost'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('social.apple.form-post')->middleware('throttle:20,1');
