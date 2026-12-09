<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Platform-wide settings from the administration console. Which changes are risky and need confirm_risky is the
 * controller's decision.
 */
class UpdateConsoleSettingsRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::SETTINGS_MANAGE;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'platform_name' => ['required', 'string', 'min:2', 'max:80'],
            'default_timezone' => ['required', Rule::in(PlatformSettingsController::TIMEZONES)],
            'default_locale' => ['required', Rule::in(array_keys(PlatformSettingsController::LOCALES))],
            'supported_currencies' => ['required', 'array', 'min:1'],
            'supported_currencies.*' => [Rule::in(PlatformSettingsController::CURRENCIES)],
            'supported_payment_methods' => ['required', 'array', 'min:1'],
            'supported_payment_methods.*' => [Rule::in(array_keys(PlatformSettingsController::PAYMENT_METHODS))],
            'mandatory_2fa_for_admins' => ['nullable', 'boolean'],
            'admin_session_timeout_minutes' => ['required', 'integer', 'min:5', 'max:480'],
            'attendee_session_timeout_days' => ['required', 'integer', 'min:1', 'max:90'],
            'audit_retention_days' => ['required', 'integer', 'min:365', 'max:3650'],
            'pii_scrub_days' => ['required', 'integer', 'min:30', 'max:3650'],
            'confirm_risky' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'audit_retention_days.min' => 'Audit history must be kept for at least 365 days.',
            'supported_payment_methods.min' => 'Keep at least one payment method so attendees can pay.',
        ];
    }
}
