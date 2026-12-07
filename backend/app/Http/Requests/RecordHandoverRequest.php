<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Handing over (or taking back) some of one order line at a station. Whether the change is allowed, overrides
 * included, is OrderOperationsService's decision.
 */
class RecordHandoverRequest extends FormRequest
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
            'quantity_delta' => ['required', 'integer', 'between:-100,100', 'not_in:0'],
            'station' => ['nullable', 'string', 'max:64'],
            'action_type' => ['nullable', Rule::in(['collection', 'reversal', 'supervisor_override'])],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'supervisor_name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
