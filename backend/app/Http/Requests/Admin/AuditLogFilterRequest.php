<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Filters for the administrator audit log.
 */
class AuditLogFilterRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::AUDIT_VIEW;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'action' => ['nullable', 'string', 'max:64'],
            'actor' => ['nullable', 'string', 'max:100'],
            'outcome' => ['nullable', Rule::in(['success', 'denied', 'failed'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'pii' => ['nullable', 'boolean'],
        ];
    }
}
