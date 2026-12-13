<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\EventOversightController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Filters for the administrator event list.
 */
class EventOversightFilterRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::EVENTS_VIEW;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(array_keys(EventOversightController::TABS))],
            'status' => ['nullable', Rule::in(EventOversightController::STATUSES)],
            'ordering' => ['nullable', Rule::in(['open', 'closed'])],
        ];
    }
}
