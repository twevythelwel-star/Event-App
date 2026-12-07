<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\OrderOperationsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moving an order to another fulfillment status. Whether the move is allowed is OrderOperationsService's decision.
 */
class UpdateOrderFulfillmentRequest extends FormRequest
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
            'fulfillment_status' => ['required', Rule::in(OrderOperationsService::FULFILLMENT_STATUSES)],
        ];
    }
}
