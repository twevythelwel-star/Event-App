<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Editing an event: every field is optional, and the host may also open or close ordering.
 */
class UpdateHostEventRequest extends HostEventRequest
{
    protected function eventId(): ?string
    {
        return (string) $this->route('eventId');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function actionRules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:3', 'max:200'],
            'date_str' => ['sometimes', 'string', 'min:3', 'max:100'],
            'time_str' => ['sometimes', 'string', 'max:100'],
            'venue_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:200'],
            'venue_address' => ['sometimes', 'string', 'max:500'],
            'street_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'state_code' => $this->stateCodeRules(false, false),
            'zip_code' => $this->postalCodeRules(false, false),
            'organizer_phone' => ['sometimes', 'string', 'max:40'],
            'advance_order_deadline' => ['sometimes', 'date'],
            'is_ordering_open' => ['sometimes', 'boolean'],
        ];
    }
}
