<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An administrator's decision on a reported event image: restore it (the report was unfounded) or uphold
 * it (the image stays hidden). The report's event decides which gate applies, checked in the controller.
 */
class ResolveImageReportRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        // The real ability is per-event (Admin::EVENT_MODERATE on the report's event); this request only
        // needs the report's id validated, so the base gate is the console's own access check.
        return AdminAuthorization::ACCESS;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['restore', 'uphold'])],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
