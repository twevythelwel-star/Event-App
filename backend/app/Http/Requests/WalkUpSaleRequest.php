<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A walk-up Box Office / Kitchen POS sale rung up at the staff terminal. Who may sell is decided by the route's
 * worker.permission:record_cash_received middleware; this request only shapes the input.
 */
class WalkUpSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'min:2', 'max:120'],
            'customer_phone' => ['required', 'string', 'regex:/^[0-9+().\-\s]{7,25}$/'],
            'email' => ['nullable', 'email', 'max:190'],
            'items' => ['required', 'array', 'max:80'],
            'items.*.id' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:50'],
            'amount_tendered' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'waiver_accepted' => ['nullable', 'boolean'],
            'registration_answers' => ['nullable', 'array', 'max:30'],
            'registration_answers.*' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'customer_phone.regex' => 'Enter the buyer\'s phone number so their tickets and pickup alerts reach them.',
        ];
    }
}
