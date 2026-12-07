<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a reward campaign a host creates. Who may create one is the route's job (account.type:event_host);
 * whether the organizer or event named belongs to the host is checked by the controller after validation.
 */
class StoreRewardCampaignRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'points_reward' => ['required', 'integer', 'min:1', 'max:1000000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
            'organizer_id' => ['nullable', 'string', 'max:100'],
            'event_id' => ['nullable', 'string', 'max:100'],
        ];
    }
}
