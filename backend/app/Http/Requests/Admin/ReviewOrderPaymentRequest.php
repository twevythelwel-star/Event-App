<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Order;
use App\Services\OrderOperationsService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An administrator's decision on a manually paid order. What the decision does is OrderOperationsService's
 * business.
 */
class ReviewOrderPaymentRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::PAYMENT_REVIEW;
    }

    private ?Order $reviewedOrder = null;

    /** The order under review, from any tenant; unknown ids answer 404 before the gate is asked. */
    public function record(): Order
    {
        return $this->reviewedOrder ??= Order::allTenants()->whereKey((string) $this->route('order'))->firstOrFail();
    }

    protected function abilityArguments(): array
    {
        return [$this->record()];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(OrderOperationsService::MANUAL_PAYMENT_STATUSES)],
            'amount_paid' => ['nullable', 'required_if:status,partially_paid', 'numeric', 'min:0.01'],
            'rejection_reason' => ['nullable', 'required_if:status,rejected', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount_paid.required_if' => 'Enter the amount received for a partial payment.',
            'rejection_reason.required_if' => 'Give a reason for rejecting this payment. The customer is told.',
            'confirm.accepted' => 'Tick the box to confirm this payment decision.',
        ];
    }
}
