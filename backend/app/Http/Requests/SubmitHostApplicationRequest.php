<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\BusinessType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An attendee applying to become an Event Host, from the web form or the API. The identity document is only
 * required to be a file here: HostIdentityVerificationService::validateAndScanDocument checks its type, size and
 * content before anything is stored.
 */
class SubmitHostApplicationRequest extends FormRequest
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
            'organization_name' => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'country' => ['required', 'string', Rule::in(['JM', 'US'])],
            'contact_phone' => ['required', 'string', 'max:32'],
            'website_or_social' => ['nullable', 'string', 'max:255'],
            'legal_full_name' => ['nullable', 'string', 'max:255'],
            'business_entity_type' => ['nullable', 'string', 'max:64'],
            'business_type' => ['required', 'string', Rule::in(BusinessType::values())],
            'government_id_type' => ['nullable', 'string', 'max:64'],
            'government_id_last4' => ['nullable', 'string', 'max:16'],
            'document_expires_at' => ['nullable', 'date'],
            'identity_document' => ['nullable', 'file'],
            'food_handler_permit_number' => ['nullable', 'string', 'max:120'],
            'alcohol_license_number' => ['nullable', 'string', 'max:120'],
            'ack_independent_compliance' => ['sometimes', 'accepted'],
            'ack_food_safety_temperatures' => ['sometimes', 'accepted'],
            'ack_allergen_disclosure' => ['sometimes', 'accepted'],
            'ack_permits_and_inspections' => ['sometimes', 'accepted'],
            'ack_alcohol_compliance' => ['sometimes', 'accepted'],
            'ack_identity_accountability' => ['sometimes', 'accepted'],
            'enforce_host_compliance' => ['nullable', 'boolean'],
        ];
    }
}
