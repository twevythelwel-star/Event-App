<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Registering an account through the API. The mandatory policies are always accepted one by one; there is no way to
 * register without them.
 */
class RegisterAccountRequest extends FormRequest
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
        // The mandatory policies are always accepted one by one; there is no way to register without them.
        $policyRule = ['required', 'accepted'];

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'agree_terms' => ['sometimes', 'accepted'],
            'referral_code' => ['nullable', 'string', 'max:24'],
            'accept_platform_terms' => $policyRule,
            'accept_food_safety_disclaimer' => $policyRule,
            'accept_alcohol_policy' => $policyRule,
            'accept_host_responsibility' => ['nullable', 'boolean'],
            'enforce_policy_acknowledgements' => ['nullable', 'boolean'],
        ];
    }
}
