<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Which notification channels the platform sends on.
 */
class UpdateNotificationSettingsRequest extends AdminAbilityRequest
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
            'email_notifications_enabled' => ['boolean'],
            'sms_notifications_enabled' => ['boolean'],
            'push_notifications_enabled' => ['boolean'],
        ];
    }
}
