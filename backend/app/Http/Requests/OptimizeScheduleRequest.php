<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use App\Services\EventManagementService;
use App\Services\Events\EventSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The activities and constraints the schedule optimiser arranges for an event the host manages. authorize() loads the event through EventManagementService::findEvent, so an event the host cannot manage
 * answers 404 before the form is validated, as it did in the controller.
 */
class OptimizeScheduleRequest extends FormRequest
{
    private ?Event $managedEvent = null;

    public function authorize(): bool
    {
        $this->managedEvent = app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('eventId'));

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'activities' => ['required', 'array', 'min:1', 'max:60'],
            'activities.*.title' => ['required', 'string', 'min:1', 'max:200'],
            'activities.*.kind' => ['sometimes', 'nullable', 'string', 'max:32'],
            'activities.*.duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:480'],
            'activities.*.performer_names' => ['sometimes', 'nullable', 'array', 'max:10'],
            'activities.*.performer_names.*' => ['string', 'max:120'],
            'activities.*.stage' => ['sometimes', 'nullable', 'string', 'max:120'],
            'constraints' => ['sometimes', 'nullable', 'array'],
            'constraints.date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'constraints.doors_open' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
            'constraints.start_time' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
            'constraints.end_time' => ['sometimes', 'nullable', 'regex:'.EventSchedule::TIME],
        ];
    }

    public function event(): Event
    {
        return $this->managedEvent ?? app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('eventId'));
    }
}
