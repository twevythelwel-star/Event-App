<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class StorePasskeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->isActive();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'credential_id' => ['required', 'string', 'max:512'],
            'client_data_json' => ['required', 'string', 'max:4096'],
            'attestation_object' => ['nullable', 'string', 'max:16384'],
            'authenticator_data' => ['nullable', 'string', 'max:4096'],
            'public_key_spki' => ['nullable', 'string', 'max:4096'],
            'algorithm' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'transports' => ['nullable', 'array', 'max:6'],
            'transports.*' => ['string', 'max:24'],
        ];
    }
}
