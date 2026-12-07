<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\OrderOperationsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A manual payment decision on an order (verify, reject...). Which transitions are allowed, and who may make them,
 * is OrderOperationsService's decision.
 */
class UpdateOrderPaymentRequest extends FormRequest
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
            'status' => ['required', Rule::in(OrderOperationsService::MANUAL_PAYMENT_STATUSES)],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
