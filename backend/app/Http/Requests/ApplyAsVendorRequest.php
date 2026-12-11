<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use App\Models\VendorApplication;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A business applying to vend at a published event. authorize() loads the event first (a draft or unknown event
 * answers 404 before validation, as it did in the controller), because the event decides whether its vendor terms
 * must be accepted.
 */
class ApplyAsVendorRequest extends FormRequest
{
    private ?Event $publishedEvent = null;

    public function authorize(): bool
    {
        $this->publishedEvent = Event::allTenants()->where('status', 'published')->findOrFail((string) $this->route('id'));

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', Rule::in(array_keys(VendorApplication::CATEGORIES))],
            'offer_id' => ['nullable', 'string', 'max:64'],
            'business_name' => ['required', 'string', 'max:150'],
            'contact_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'min:7', 'max:40'],
            'description' => ['required', 'string', 'min:10', 'max:3000'],
            'website' => ['nullable', 'string', 'max:300'],
            'needs' => ['nullable', 'string', 'max:1000'],
            'agree' => $this->event()->vendor_terms ? ['accepted'] : ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'agree.accepted' => "Agree to the host's vendor terms to apply.",
        ];
    }

    public function event(): Event
    {
        return $this->publishedEvent ?? Event::allTenants()->where('status', 'published')->findOrFail((string) $this->route('id'));
    }
}
