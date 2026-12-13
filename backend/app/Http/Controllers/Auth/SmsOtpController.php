<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SendSmsOtpRequest;
use App\Http\Requests\Auth\VerifySmsOtpRequest;
use App\Services\Auth\SmsOtpService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Passwordless SMS 6-digit OTP sign-in for phone-first festival attendees and on-site staff.
 */
class SmsOtpController extends Controller
{
    private const CODES_PER_PHONE = 3;

    private const PHONE_WINDOW_SECONDS = 900;

    public function send(SendSmsOtpRequest $request, SmsOtpService $otp): RedirectResponse
    {
        $rawPhone = (string) $request->validated('phone');
        $normalized = SmsOtpService::normalizePhone($rawPhone);
        if ($normalized === null) {
            return redirect()->route('login')
                ->withErrors(['phone' => 'Enter a valid 10-digit US/Caribbean or international mobile number.']);
        }

        $limiterKey = 'sms-otp:'.hash('sha256', $normalized);
        if (! RateLimiter::tooManyAttempts($limiterKey, self::CODES_PER_PHONE)) {
            RateLimiter::hit($limiterKey, self::PHONE_WINDOW_SECONDS);
            $otp->sendLoginCode($normalized);
        }

        $request->session()->put('auth.sms_otp_phone', $normalized);

        return redirect()->route('sms-otp.verify.form')
            ->with('status', 'If an active account matches that mobile number, a 6-digit code is on its way. It expires in 10 minutes.');
    }

    public function showVerifyForm(Request $request): View|RedirectResponse
    {
        $phone = (string) $request->session()->get('auth.sms_otp_phone', '');
        if ($phone === '') {
            return redirect()->route('login');
        }

        return view('auth.sms-otp-verify', [
            'phone' => $phone,
        ]);
    }

    public function verify(VerifySmsOtpRequest $request, SmsOtpService $otp, TwoFactorService $twoFactor): RedirectResponse
    {
        $phone = (string) $request->validated('phone');
        $code = (string) $request->validated('code');

        $user = $otp->verifyLoginCode($phone, $code);
        if ($user === null) {
            return back()
                ->withInput(['phone' => $phone])
                ->withErrors(['code' => 'That 6-digit code is invalid, expired, or has been used too many times.']);
        }

        $request->session()->forget('auth.sms_otp_phone');

        if ($twoFactor->isEnrolled($user)) {
            $twoFactor->beginChallenge($request, $user, false, SocialAuthService::dashboardRouteFor($user));

            return redirect()->route('two-factor.challenge');
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route(SocialAuthService::completeLogin($user, 'SMS code')));
    }
}
