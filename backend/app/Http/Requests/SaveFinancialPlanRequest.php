<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use App\Services\EventManagementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The pre-publish profitability plan for an event the host manages: expected costs and revenue in major units. authorize() loads the event through EventManagementService::findEvent, so an event the host cannot manage
 * answers 404 before the form is validated, as it did in the controller.
 */
class SaveFinancialPlanRequest extends FormRequest
{
    private ?Event $managedEvent = null;

    public function authorize(): bool
    {
        $this->managedEvent = app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('event'));

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', 'size:3'],
            'venue_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'food_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'staff_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'marketing_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'other_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'expected_tickets' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'expected_ticket_revenue' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'expected_food_revenue' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function event(): Event
    {
        return $this->managedEvent ?? app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('event'));
    }
}
