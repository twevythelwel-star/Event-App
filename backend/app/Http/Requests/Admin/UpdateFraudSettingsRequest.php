<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Platform fraud-prevention limits.
 */
class UpdateFraudSettingsRequest extends AdminAbilityRequest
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
            'fraud_detection_enabled' => ['boolean'],
            'max_orders_per_ip_hour' => ['required', 'integer', 'min:1', 'max:100'],
            'max_amount_per_order_minor' => ['required', 'integer', 'min:100', 'max:10000000'], // $0.01 to $100,000
            'require_3ds_above_minor' => ['required', 'integer', 'min:0', 'max:10000000'],
        ];
    }
}
