<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\LocationAddressNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A draft snapshot saved while the host fills in the event creation wizard. Every field is optional, since a draft
 * may be saved at any step; the controller fills placeholders before storing it as a draft.
 */
class AutosaveEventDraftRequest extends FormRequest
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
            'ticket_tiers_submitted' => ['sometimes', 'boolean'],
            'title' => ['nullable', 'string', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:128', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:128'],
            'traditions' => ['nullable', 'array', 'max:4'],
            'traditions.*' => ['string', Rule::in(array_keys((array) config('traditions', [])))],
            'event_date_iso' => ['nullable', 'date_format:Y-m-d'],
            'date_str' => ['nullable', 'string', 'max:128'],
            'time_str' => ['nullable', 'string', 'max:128'],
            'timezone' => ['nullable', Rule::in(LocationAddressNormalizer::supportedTimezones())],
            'venue_name' => ['nullable', 'string', 'max:255'], 'street_address' => ['nullable', 'string', 'max:255'],
            'venue_building_name' => ['nullable', 'string', 'max:180'], 'city' => ['nullable', 'string', 'max:120'],
            'state_code' => ['nullable', 'string', 'size:2', Rule::exists('us_states', 'code')->where('is_enabled', true)], 'zip_code' => ['nullable', 'regex:/^\d{5}(?:-\d{4})?$/'],
            'organizer_name' => ['nullable', 'string', 'max:255'], 'organizer_phone' => ['nullable', 'string', 'max:32'],
            'organizer_whatsapp' => ['nullable', 'string', 'max:32'], 'organizer_email' => ['nullable', 'email', 'max:255'],
            'advance_order_deadline' => ['nullable', 'date'], 'packaging_fee_usd' => ['nullable', 'numeric', 'min:0'],
            'pickup_instructions' => ['nullable', 'string', 'max:1000'], 'refund_policy_deadline_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'refund_policy_notes' => ['nullable', 'string', 'max:2000'],
            'payment_policy_submitted' => ['nullable', 'boolean'],
            'enable_cash' => ['nullable', 'boolean'],
            'enable_zelle' => ['nullable', 'boolean'],
            'enable_cashapp' => ['nullable', 'boolean'],
            'enable_bank' => ['nullable', 'boolean'],
            'zelle_handle' => ['nullable', 'string', 'max:128', 'regex:/^([^\s@]+@[^\s@]+\.[^\s@]+|\+?[0-9][0-9\s().-]{6,})$/'],
            'zelle_instructions' => ['nullable', 'string', 'max:2000'],
            'cashapp_handle' => ['nullable', 'string', 'max:64', 'regex:/^\$?[A-Za-z0-9_]{1,20}$/'],
            'cash_app_instructions' => ['nullable', 'string', 'max:2000'],
            'bank_transfer_instructions' => ['nullable', 'string', 'max:2000'],
            'require_transfer_reference' => ['nullable', 'boolean'],
            'require_sender_name' => ['nullable', 'boolean'],
            'ticket_tiers' => ['nullable', 'array', 'max:20'], 'ticket_tiers.*.name' => ['nullable', 'string', 'max:120'],
            'ticket_tiers.*.price' => ['nullable', 'numeric', 'min:0'], 'ticket_tiers.*.available_stock' => ['nullable', 'integer', 'min:1'],
            'ticket_tiers.*.max_per_customer' => ['nullable', 'integer', 'min:1', 'max:100'],
            'ticket_tiers.*.description' => ['nullable', 'string', 'max:300'], 'ticket_tiers.*.sale_start' => ['nullable', 'date'],
            'ticket_tiers.*.sale_end' => ['nullable', 'date'],
        ];
    }
}
