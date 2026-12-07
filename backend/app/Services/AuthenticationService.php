<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserRole;
use App\Support\AuthEmails;
use App\Support\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AuthenticationService
{
    /**
     * Register a new user account with default Attendee role and transactional profile persistence.
     *
     * @param  array<string, mixed>  $data
     * @return array{success: bool, user: User, message: string, redirect_route: string}
     *
     * @throws \InvalidArgumentException|SecurityException
     */
    public static function register(array $data): array
    {
        // 1. Enforce strict anti-escalation security check: browser can NEVER request system_admin or admin
        SystemAdminProvisioningService::assertPublicRegistrationSafe($data);

        // 2. Validate required registration fields
        $firstName = trim((string) ($data['first_name'] ?? ''));
        $lastName = trim((string) ($data['last_name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $passwordConfirm = (string) ($data['password_confirmation'] ?? '');
        $agreeTerms = ! empty($data['agree_terms']);

        if (empty($firstName) || empty($lastName)) {
            throw new \InvalidArgumentException('First name and last name are required.');
        }

        if (empty($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('A valid email address is required.');
        }

        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters in length.');
        }

        if ($password !== $passwordConfirm) {
            throw new \InvalidArgumentException('Password confirmation does not match.');
        }

        if (! $agreeTerms && empty($data['accept_platform_terms'])) {
            throw new \InvalidArgumentException('You must agree to the platform terms and privacy policy.');
        }

        // Validate mandatory individual policy acknowledgements (Platform Terms, Food Safety Disclaimer, Alcohol Policy)
        // Always explicit: each policy is accepted individually, or nobody is registered and nothing is recorded.
        LegalComplianceService::assertRegistrationPoliciesAccepted($data, requireExplicitIndividual: true);

        // 3. Database uniqueness check
        if (User::where('email', $email)->exists()) {
            throw new \InvalidArgumentException('An account with this email address already exists.');
        }

        // 4. Atomic multi-record registration transaction
        $user = DB::transaction(function () use ($firstName, $lastName, $email, $password, $data) {
            $hashedPassword = Hash::make($password);

            $user = User::create([
                'name' => "{$firstName} {$lastName}",
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => ! empty($data['phone']) ? trim((string) $data['phone']) : null,
                'password' => $hashedPassword,
                'status' => 'active',
                'preferred_display_currency' => in_array($data['preferred_display_currency'] ?? 'USD', Currency::supportedCodes(), true)
                    ? ($data['preferred_display_currency'] ?? 'USD')
                    : 'USD',
                'preferred_language' => 'en',
                'current_context_role' => AccountType::ATTENDEE->value,
                'is_system_admin' => false,
                'agreed_to_terms_at' => now(),
            ]);

            // Assign default primary account role: Attendee
            UserRole::create([
                'user_id' => $user->id,
                'role' => AccountType::ATTENDEE->value,
                'is_active' => true,
                'assigned_at' => now(),
            ]);

            return $user;
        });

        // 4a. Guest orders placed with this email join the account only once email ownership is verified.
        if (! empty($user->email_verified_at)) {
            try {
                app(GuestOrderService::class)->mergeForUser($user);
            } catch (\Throwable) {
                // Registration must never fail because a guest-order link could not be written.
            }
        }

        // 4b. Persist auditable mandatory policy acceptance records (UTC timestamp, IP, user-agent, version, context)
        $policyAcceptances = LegalComplianceService::recordRegistrationAcceptances(
            $user,
            $data,
            isset($data['ip_address']) ? (string) $data['ip_address'] : null,
            isset($data['user_agent']) ? (string) $data['user_agent'] : null
        );

        // 5. Immutable security audit log
        $auditId = (string) Str::uuid();
        SecurityAuditLog::create([
            'id' => $auditId,
            'user_id' => $user->id,
            'actor_role' => AccountType::ATTENDEE->value,
            'action' => 'user_registered',
            'target_entity' => 'users',
            'target_id' => (string) $user->id,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'WebBrowser/1.0',
            'details' => "User {$user->email} registered with default Attendee role.",
            'is_pii_access' => false,
            'created_at' => now(),
        ]);

        // 6. Branded verification email — failures are logged inside AuthEmails, never fatal.
        if (empty($user->email_verified_at)) {
            AuthEmails::sendVerification($user);
        }

        return [
            'success' => true,
            'user' => $user,
            'policy_acceptances' => $policyAcceptances,
            'message' => 'Registration successful! Welcome to EventBite.',
            'redirect_route' => 'attendee.dashboard',
        ];
    }

    /**
     * Authenticate user credentials and resolve their authorized dashboard route.
     *
     * @return array{success: bool, user?: User, error?: string, redirect_route?: string}
     */
    public static function login(string $email, string $password, bool $remember = false): array
    {
        $normalizedEmail = strtolower(trim($email));

        $user = User::where('email', $normalizedEmail)->first();

        // Generic error on missing user or incorrect password to prevent user enumeration
        if (! $user || ! Hash::check($password, (string) $user->password)) {
            return [
                'success' => false,
                'error' => 'Invalid email address or password.',
            ];
        }

        // Account status check
        if ($user->isSuspended()) {
            return [
                'success' => false,
                'error' => 'Your account is suspended. Please contact platform support.',
            ];
        }
        if ($user->isDeactivated()) {
            return [
                'success' => false,
                'error' => 'This account has been closed. Contact support if you believe this is a mistake.',
            ];
        }

        // Resolve dashboard route based on user's authorized active context
        $activeRole = $user->getActiveRole();
        $redirectRoute = ContextSwitchingService::getDashboardRouteForRole($activeRole);

        // Security Audit Log for successful authentication
        SecurityAuditLog::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $activeRole->value,
            'action' => 'user_logged_in',
            'target_entity' => 'users',
            'target_id' => (string) $user->id,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'WebBrowser/1.0',
            'details' => "User {$user->email} authenticated successfully into {$activeRole->value} dashboard.",
            'is_pii_access' => false,
            'created_at' => now(),
        ]);

        return [
            'success' => true,
            'user' => $user,
            'redirect_route' => $redirectRoute,
        ];
    }

    /**
     * Generate an expiring, cryptographic password-reset token.
     */
    public static function createPasswordResetToken(string $email): string
    {
        $normalizedEmail = strtolower(trim($email));

        // Generate unguessable 64-char token
        $plainToken = bin2hex(random_bytes(32));
        $hashedToken = hash('sha256', $plainToken);

        // Store hashed token in database
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $normalizedEmail],
            [
                'token' => $hashedToken,
                'created_at' => now(),
            ]
        );

        return $plainToken;
    }

    /**
     * Create a single-use passwordless sign-in token (15-minute expiry).
     * Returns the plain token for the emailed link; only its hash is stored.
     */
    public static function createMagicLoginToken(string $email): ?string
    {
        $normalizedEmail = strtolower(trim($email));
        $user = User::where('email', $normalizedEmail)->first();
        if (! $user || $user->isSuspended() || $user->isDeactivated()) {
            return null;
        }

        $plainToken = bin2hex(random_bytes(32));
        DB::table('magic_login_tokens')->updateOrInsert(
            ['email' => $normalizedEmail],
            ['token' => hash('sha256', $plainToken), 'created_at' => now()]
        );

        return $plainToken;
    }

    /**
     * Consume a magic-login token: valid hash + inside the 15-minute window,
     * then deleted so the link works exactly once.
     */
    public static function consumeMagicLoginToken(string $email, string $plainToken): ?User
    {
        $normalizedEmail = strtolower(trim($email));
        $record = DB::table('magic_login_tokens')->where('email', $normalizedEmail)->first();
        if (! $record) {
            return null;
        }

        DB::table('magic_login_tokens')->where('email', $normalizedEmail)->delete();

        $createdAt = $record->created_at instanceof \DateTimeInterface
            ? $record->created_at
            : new \DateTime((string) $record->created_at);
        if ((time() - $createdAt->getTimestamp()) / 60 > 15) {
            return null;
        }
        if (! hash_equals((string) $record->token, hash('sha256', $plainToken))) {
            return null;
        }

        // Re-checked at use: an account suspended after the link was sent must not get in.
        $user = User::where('email', $normalizedEmail)->first();
        if (! $user || $user->isSuspended() || $user->isDeactivated()) {
            return null;
        }

        return $user;
    }

    /**
     * Reset user password using token hash with expiry check (60 minutes).
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public static function resetPassword(string $email, string $plainToken, string $newPassword): array
    {
        $normalizedEmail = strtolower(trim($email));

        if (strlen($newPassword) < 8) {
            return [
                'success' => false,
                'error' => 'Password must be at least 8 characters in length.',
            ];
        }

        $record = DB::table('password_reset_tokens')->where('email', $normalizedEmail)->first();
        if (! $record) {
            return [
                'success' => false,
                'error' => 'Invalid or expired password reset link.',
            ];
        }

        // Check 60-minute expiry window
        $createdAt = $record->created_at instanceof \DateTimeInterface
            ? $record->created_at
            : new \DateTime((string) $record->created_at);
        $diffMinutes = (time() - $createdAt->getTimestamp()) / 60;
        if ($diffMinutes > 60) {
            DB::table('password_reset_tokens')->where('email', $normalizedEmail)->delete();

            return [
                'success' => false,
                'error' => 'This password reset link has expired. Please request a new one.',
            ];
        }

        // Verify token hash
        $expectedHash = hash('sha256', $plainToken);
        if (! hash_equals($record->token, $expectedHash)) {
            return [
                'success' => false,
                'error' => 'Invalid password reset token.',
            ];
        }

        // Update user password and clear token
        $user = User::where('email', $normalizedEmail)->first();
        if (! $user) {
            return [
                'success' => false,
                'error' => 'User account not found.',
            ];
        }

        $user->password = Hash::make($newPassword);
        $user->remember_token = Str::random(60);
        $user->save();

        DB::table('password_reset_tokens')->where('email', $normalizedEmail)->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        // Audit password reset event
        SecurityAuditLog::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $user->getActiveRole()->value,
            'action' => 'password_reset_completed',
            'target_entity' => 'users',
            'target_id' => (string) $user->id,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'WebBrowser/1.0',
            'details' => "Password reset completed successfully for {$user->email}.",
            'is_pii_access' => false,
            'created_at' => now(),
        ]);

        return [
            'success' => true,
            'message' => 'Password has been reset successfully. You may now sign in.',
        ];
    }
}
