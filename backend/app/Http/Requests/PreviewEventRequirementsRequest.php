<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Compliance\ComplianceEventRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The event details the requirements preview needs (location, food and alcohol service) to list the permits and
 * declarations that would apply, before the event exists.
 */
class PreviewEventRequirementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'event_id' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', 'max:128'],
            'state_code' => ['nullable', 'string', 'max:2'],
            'city' => ['nullable', 'string', 'max:120'],
            'compliance_jurisdiction_county' => ['nullable', 'string', 'max:120'],
            'compliance_jurisdiction_municipality' => ['nullable', 'string', 'max:120'],
            'supports_food_ordering' => ['nullable', 'string', 'max:5'],
            'serves_alcohol' => ['nullable', 'string', 'max:5'],
            'food_service_mode' => ['nullable', Rule::in(array_keys(ComplianceEventRule::FOOD_MODES))],
            'alcohol_service_mode' => ['nullable', Rule::in(array_keys(ComplianceEventRule::ALCOHOL_MODES))],
            'uses_licensed_caterer' => ['nullable', 'string', 'max:5'],
            'uses_licensed_alcohol_vendor' => ['nullable', 'string', 'max:5'],
            'food_prepared_elsewhere' => ['nullable', 'string', 'max:5'],
            'food_prep_state_code' => ['nullable', 'string', 'max:2'],
            'food_prep_county' => ['nullable', 'string', 'max:120'],
            'food_prep_city' => ['nullable', 'string', 'max:120'],
            'alcohol_served_elsewhere' => ['nullable', 'string', 'max:5'],
            'alcohol_service_state_code' => ['nullable', 'string', 'max:2'],
            'alcohol_service_county' => ['nullable', 'string', 'max:120'],
            'alcohol_service_city' => ['nullable', 'string', 'max:120'],
        ];
    }
}
