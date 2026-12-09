<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AccountType;
use App\Support\Currency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateHostSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Which organizer is checked in the controller; here, only hosts may change host settings at all.
        return $this->user()?->hasRole(AccountType::EVENT_HOST) ?? false;
    }

    public function rules(): array
    {
        return [
            'default_currency' => ['nullable', 'string', Rule::in(Currency::supportedCodes())],
            'default_timezone' => ['nullable', 'string', 'timezone'],
            'default_location' => ['nullable', 'string', 'max:255'],
            'default_order_deadline_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'default_pickup_instructions' => ['nullable', 'string', 'max:1000'],
            'enable_card' => ['nullable', 'boolean'],
            'enable_cash' => ['nullable', 'boolean'],
            'enable_zelle' => ['nullable', 'boolean'],
            'enable_cashapp' => ['nullable', 'boolean'],
            'enable_bank' => ['nullable', 'boolean'],
            'zelle_instructions' => ['nullable', 'string', 'max:500'],
            'cash_app_instructions' => ['nullable', 'string', 'max:255'],
            'zelle_handle' => ['nullable', 'string', 'max:128', 'regex:/^([^\s@]+@[^\s@]+\.[^\s@]+|\+?[0-9][0-9\s().-]{6,})$/'],
            'cashapp_handle' => ['nullable', 'string', 'max:64', 'regex:/^\$?[A-Za-z0-9_]{1,20}$/'],
            'bank_transfer_instructions' => ['nullable', 'string', 'max:1000'],
            'require_transfer_reference' => ['nullable', 'boolean'],
            'require_sender_name' => ['nullable', 'boolean'],
            'require_receipt_snapshot' => ['nullable', 'boolean'],
            'partial_payments_enabled' => ['nullable', 'boolean'],
            'deposit_percentage' => ['nullable', 'integer', 'min:10', 'max:90'],
            'refund_policy_deadline_hours' => ['nullable', 'integer', 'min:0', 'max:168'],
            'refund_policy_notes' => ['nullable', 'string', 'max:1000'],
            'refund_policy_mode' => ['nullable', 'in:manual_full_only,manual_full_and_partial,non_refundable'],
            'host_cancellation_policy' => ['nullable', 'in:contact_organizer,manual_refund_if_supported'],
            'postponement_policy' => ['nullable', 'in:tickets_valid_for_new_date,contact_organizer'],
            'weather_cancellation_policy' => ['nullable', 'in:contact_organizer,reschedule_tickets_valid,manual_refund_if_supported'],
            'food_order_cancellation_deadline_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'food_order_modification_deadline_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'food_prep_buffer_percent' => ['nullable', 'integer', 'min:0', 'max:50'],
            'max_event_capacity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_per_item_portions' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'stations' => ['nullable', 'string', 'max:500'],
            'enforce_anti_duplicate_redemption' => ['nullable', 'boolean'],
            'allow_partial_collection' => ['nullable', 'boolean'],
            'organizer_bio' => ['nullable', 'string', 'max:2000'],
            'organizer_tagline' => ['nullable', 'string', 'max:140'],
            'organizer_accent' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'organizer_website' => ['nullable', 'string', 'max:255'],
            'organizer_instagram' => ['nullable', 'string', 'max:255'],
            'organizer_facebook' => ['nullable', 'string', 'max:255'],
            'organizer_x' => ['nullable', 'string', 'max:255'],
            'organizer_tiktok' => ['nullable', 'string', 'max:255'],
            'organizer_youtube' => ['nullable', 'string', 'max:255'],
        ];
    }
}
