<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\EventManagementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A host moving one of their events to another status. Whether that move is allowed (publication gates,
 * ownership) is EventManagementService's decision; this only checks the status is one that exists.
 */
class SetEventStatusRequest extends FormRequest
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
            'status' => ['required', Rule::in(EventManagementService::STATUSES)],
        ];
    }
}
