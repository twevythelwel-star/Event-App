<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a host-specific reward. Whether the campaign or organizer named belongs to the host is checked by the
 * controller after validation (a campaign the host does not manage answers 404).
 */
class StoreRewardRequest extends FormRequest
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
            'type' => ['required', 'string', 'in:discount,perk,merchandise'],
            'points_cost' => ['required', 'integer', 'min:1', 'max:1000000'],
            'inventory' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'campaign_id' => ['nullable', 'uuid'],
            'organizer_id' => ['nullable', 'string', 'max:100'],
        ];
    }
}
