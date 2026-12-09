<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\QrCodeConfigurationController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Platform defaults for event QR code artwork.
 */
class UpdateQrCodeSettingsRequest extends AdminAbilityRequest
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
            'qr_design_version' => ['required', 'integer', 'min:1', 'max:10'],
            'qr_default_preset' => ['required', 'string', 'in:'.implode(',', array_keys(QrCodeConfigurationController::PRESETS))],
            'qr_enforce_design_rules' => ['boolean'],
        ];
    }
}
