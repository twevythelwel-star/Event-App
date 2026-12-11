<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Creating an event: the title, date, time, organizer phone and ordering deadline are required, and an in-person
 * or hybrid event also needs its venue, street, city, state and ZIP code.
 */
class StoreHostEventRequest extends HostEventRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function actionRules(): array
    {
        $physical = $this->isPhysical();

        return [
            'organizer_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'date_str' => ['required', 'string', 'min:3', 'max:100'],
            'time_str' => ['required', 'string', 'max:100'],
            'venue_name' => [Rule::requiredIf($physical), 'nullable', 'string', 'min:2', 'max:200'],
            'venue_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'street_address' => [$physical ? 'required' : 'nullable', 'string', 'max:255'],
            'city' => [$physical ? 'required' : 'nullable', 'string', 'max:120'],
            'state_code' => $this->stateCodeRules($physical, true),
            'zip_code' => $this->postalCodeRules($physical, true),
            'organizer_phone' => ['required', 'string', 'min:7', 'max:40'],
            'advance_order_deadline' => ['required', 'date'],
        ];
    }
}
