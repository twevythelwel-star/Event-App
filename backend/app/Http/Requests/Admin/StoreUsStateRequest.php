<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\LocationAddressNormalizer;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A new US state or territory for location settings.
 */
class StoreUsStateRequest extends AdminAbilityRequest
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
            'code' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', 'unique:us_states,code'],
            'name' => ['required', 'string', 'max:80', 'unique:us_states,name'],
            'default_timezone' => ['required', Rule::in(LocationAddressNormalizer::supportedTimezones())],
            'is_state_or_dc' => ['nullable', 'boolean'],
        ];
    }
}
