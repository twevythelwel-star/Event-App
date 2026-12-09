<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ChargeRule;
use App\Support\AdminAuthorization as Admin;
use App\Support\Currency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A platform charge rule (fee or tax): a percentage, or a fixed amount in a supported currency.
 */
class StoreChargeRuleRequest extends AdminAbilityRequest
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
            'kind' => ['required', Rule::in(ChargeRule::KINDS)],
            'label' => ['required', 'string', 'max:120'],
            'method' => ['required', Rule::in(ChargeRule::METHODS)],
            'rate_percent' => ['nullable', 'required_if:method,percent', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
            'amount' => ['nullable', 'required_unless:method,percent', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
            'currency' => ['nullable', 'required_unless:method,percent', Rule::in(Currency::supportedCodes())],
            'applies_to' => ['required', Rule::in(ChargeRule::APPLIES_TO)],
            'organizer_id' => ['nullable', 'string', Rule::exists('organizers', 'id')],
            'state_code' => ['nullable', 'string', 'size:2'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rate_percent.regex' => 'Enter the rate as a percentage, e.g. 7.5 (up to four decimal places).',
            'amount.regex' => 'Enter the amount like 2.50.',
        ];
    }
}
