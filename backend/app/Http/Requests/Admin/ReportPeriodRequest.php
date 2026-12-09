<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\ReportController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * The period (a preset number of days, or a from/to range) and optional event for administrator reports. Whether the
 * event is inside the administrator's scope is the controller's check.
 */
class ReportPeriodRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::REPORTS_VIEW;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'days' => ['nullable', 'integer', Rule::in(ReportController::PRESETS)],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'after_or_equal:from', 'required_with:from'],
            'event' => ['nullable', 'string', 'max:36'],
        ];
    }
}
