<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use App\Services\EventManagementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The range of printable quick-order table cards for an event the host manages. authorize() loads the event through
 * EventManagementService::findEvent, so an event the host cannot manage answers 404 before the range is checked.
 */
class TableCardsRequest extends FormRequest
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
            'from' => ['nullable', 'integer', 'min:1', 'max:999'],
            'to' => ['nullable', 'integer', 'min:1', 'max:999'],
        ];
    }

    public function event(): Event
    {
        return $this->managedEvent ?? app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('event'));
    }

    /** The first table number; 1 when not given. */
    public function firstTable(): int
    {
        return (int) ($this->validated('from') ?? 1);
    }

    /** The last table number: 20 cards by default, never fewer than one or more than 100. */
    public function lastTable(): int
    {
        $from = $this->firstTable();

        return max($from, min($from + 99, (int) ($this->validated('to') ?? $from + 19)));
    }
}
