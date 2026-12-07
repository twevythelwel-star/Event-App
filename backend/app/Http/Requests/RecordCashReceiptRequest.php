<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Currency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Cash received against an order, or at an event without one. Who may record it, and against what, is
 * CashLedgerService's decision.
 */
class RecordCashReceiptRequest extends FormRequest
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
            'order_id' => ['nullable', 'string'],
            'event_id' => ['nullable', 'string', 'required_without:order_id'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'currency' => ['nullable', Rule::in(Currency::supportedCodes())],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
            'received_from' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
