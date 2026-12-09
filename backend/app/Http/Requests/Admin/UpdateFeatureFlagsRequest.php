<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\FeatureFlagController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The platform feature flags switched on; any flag not listed is switched off.
 */
class UpdateFeatureFlagsRequest extends AdminAbilityRequest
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
            'feature_flags' => ['nullable', 'array'],
            'feature_flags.*' => ['string', 'in:'.implode(',', array_keys(FeatureFlagController::AVAILABLE_FLAGS))],
        ];
    }
}
