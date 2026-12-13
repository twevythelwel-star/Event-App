<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class VerifyPasskeyLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'credential_id' => ['required', 'string', 'max:512'],
            'client_data_json' => ['required', 'string', 'max:4096'],
            'authenticator_data' => ['required', 'string', 'max:4096'],
            'signature' => ['required', 'string', 'max:2048'],
        ];
    }
}
