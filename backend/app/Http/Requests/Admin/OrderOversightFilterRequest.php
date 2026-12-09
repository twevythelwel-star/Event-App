<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use App\Support\PaymentStatusPresenter as Status;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Filters for the administrator order list.
 */
class OrderOversightFilterRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::PAYMENTS_VIEW;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(array_keys(Status::GROUPS))],
            'method' => ['nullable', Rule::in(['bank', 'cash', 'card', 'zelle', 'cashapp'])],
            'event' => ['nullable', 'string', 'max:36'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ];
    }
}
