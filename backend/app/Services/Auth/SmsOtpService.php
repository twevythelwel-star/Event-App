<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\SmsOtpCode;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Notifications\NotificationNotSent;
use App\Services\Notifications\TwilioSmsSender;
use Illuminate\Support\Facades\Log;

/**
 * Passwordless SMS 6-digit One-Time Passcode (OTP) issuance and verification.
 *
 * Codes are stored only as HMAC-SHA256 digests, expire in 10 minutes, and burn
 * permanently after 5 failed verification attempts to defeat 6-digit brute force.
 */
final class SmsOtpService
{
    public const EXPIRY_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly TwilioSmsSender $sms,
    ) {}

    public static function normalizePhone(string $rawPhone): ?string
    {
        try {
            return TwilioSmsSender::toE164($rawPhone);
        } catch (NotificationNotSent) {
            return null;
        }
    }

    public static function hashCode(string $phoneE164, string $code): string
    {
        $secret = (string) config('app.key', 'eventbite-sms-otp');

        return hash_hmac('sha256', $phoneE164.':'.trim($code), $secret);
    }

    /**
     * Issue and send a 6-digit SMS sign-in code if an active account matches the phone number.
     * Never reveals to callers whether an account matched (anti-enumeration).
     */
    public function sendLoginCode(string $rawPhone): ?string
    {
        $phoneE164 = self::normalizePhone($rawPhone);
        if ($phoneE164 === null) {
            return null;
        }

        $user = $this->findActiveUserByPhone($phoneE164);
        if ($user === null) {
            return null;
        }

        // Expire any unconsumed codes previously issued for this phone.
        SmsOtpCode::where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        SmsOtpCode::create([
            'user_id' => $user->id,
            'phone_e164' => $phoneE164,
            'code_hash' => self::hashCode($phoneE164, $code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
        ]);

        $message = "EventBite sign-in code: {$code}. Expires in ".self::EXPIRY_MINUTES.' minutes. Never share this code.';

        if ($this->sms->isConfigured()) {
            try {
                $this->sms->send($phoneE164, $message);
            } catch (\Throwable $e) {
                report($e);
            }
        } else {
            Log::info('auth.sms_otp_local_fallback', [
                'user_id' => $user->id,
                'phone' => $phoneE164,
            ]);
        }

        AuditLogService::log(
            action: 'sms_otp_issued',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'Issued 6-digit SMS sign-in code.',
            actor: $user,
        );

        return $code;
    }

    /**
     * Verify a 6-digit SMS code for a phone number and consume it atomically.
     */
    public function verifyLoginCode(string $rawPhone, string $submittedCode): ?User
    {
        $phoneE164 = self::normalizePhone($rawPhone);
        if ($phoneE164 === null) {
            return null;
        }

        $record = SmsOtpCode::where('phone_e164', $phoneE164)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->with('user')
            ->latest('created_at')
            ->first();

        if ($record === null || ! $record->isUsable()) {
            return null;
        }

        $expectedHash = self::hashCode($phoneE164, $submittedCode);
        if (! hash_equals($record->code_hash, $expectedHash)) {
            $newAttempts = (int) $record->attempts + 1;
            $updates = ['attempts' => $newAttempts];
            if ($newAttempts >= self::MAX_ATTEMPTS) {
                $updates['consumed_at'] = now();
            }
            $record->forceFill($updates)->save();

            return null;
        }

        $record->forceFill(['consumed_at' => now()])->save();

        $user = $record->user;
        if ($user === null || ! $user->isActive()) {
            return null;
        }

        if ($user->phone_verified_at === null) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }

        return $user;
    }

    private function findActiveUserByPhone(string $phoneE164): ?User
    {
        $digits = preg_replace('/\D/', '', $phoneE164) ?? '';
        $nationalTen = strlen($digits) === 11 && str_starts_with($digits, '1')
            ? substr($digits, 1)
            : $digits;

        $candidates = User::where('status', 'active')
            ->whereNotNull('phone')
            ->where(function ($query) use ($phoneE164, $nationalTen): void {
                $query->where('phone', $phoneE164)
                    ->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '') LIKE ?",
                        ['%'.$nationalTen]
                    );
            })
            ->limit(10)
            ->get();

        foreach ($candidates as $candidate) {
            if (self::normalizePhone((string) $candidate->phone) === $phoneE164) {
                return $candidate;
            }
        }

        return null;
    }
}
