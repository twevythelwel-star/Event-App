<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UsState;
use App\Services\LocationAddressNormalizer;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Changes to a US state or territory. Refusing to disable a state that still has enabled target markets is the
 * controller's check.
 */
class UpdateUsStateRequest extends AdminAbilityRequest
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
            'name' => ['required', 'string', 'max:80', Rule::unique('us_states', 'name')->ignore($this->state()->code, 'code')],
            'default_timezone' => ['required', Rule::in(LocationAddressNormalizer::supportedTimezones())],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    private function state(): UsState
    {
        /** @var UsState */
        return $this->route('state');
    }
}
