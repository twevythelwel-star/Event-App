<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Event-wide ticketing settings from the ticketing studio.
 */
class SaveTicketingSettingsRequest extends FormRequest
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
            'allow_ticket_transfers' => ['nullable'],
            'waitlist_enabled' => ['nullable'],
            'registration_questions' => ['nullable', 'array', 'max:20'],
            'registration_questions.*.label' => ['nullable', 'string', 'max:200'],
            'registration_questions.*.type' => ['nullable', 'in:text,textarea,select'],
            'registration_questions.*.required' => ['nullable'],
            'registration_questions.*.options' => ['nullable', 'string', 'max:3000'],
            'waiver_text' => ['nullable', 'string', 'max:10000'],
            'faqs' => ['nullable', 'array', 'max:20'],
            'faqs.*.question' => ['nullable', 'string', 'max:300'],
            'faqs.*.answer' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
