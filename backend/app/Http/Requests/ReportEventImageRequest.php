<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ImageReport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A signed-in user's report against one image on an event page: the flyer, a host photo or a menu photo.
 */
class ReportEventImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(ImageReport::KINDS)],
            'target_id' => ['nullable', 'string', 'max:64', 'required_unless:kind,flyer'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Tell the administrators what is wrong with the image.',
            'reason.min' => 'Give a little more detail (at least 5 characters).',
        ];
    }
}
