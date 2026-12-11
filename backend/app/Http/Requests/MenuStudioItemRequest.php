<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use App\Models\MenuItem;
use App\Services\EventManagementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A single item or meal package from the menu studio's builder form. authorize() loads the event through
 * EventManagementService::findEvent and, when editing, the item on that event, so an event the host cannot manage
 * or an item from another event answers 404 before the form is validated, as it did in the controller.
 */
class MenuStudioItemRequest extends FormRequest
{
    private ?Event $managedEvent = null;

    private ?MenuItem $editedItem = null;

    public function authorize(): bool
    {
        $this->managedEvent = app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('id'));
        if ($this->route('itemId') !== null) {
            $this->editedItem = MenuItem::withoutGlobalScopes()->where('event_id', $this->managedEvent->id)
                ->whereKey((string) $this->route('itemId'))->firstOrFail();
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $traditions = array_keys((array) config('traditions', []));

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'category' => ['required', 'string', 'max:80'],
            'cuisine' => ['nullable', 'string', Rule::in($traditions)],
            'description' => ['nullable', 'string', 'max:1000'],
            'ingredients' => ['nullable', 'string', 'max:1000'],
            'guest_instructions' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0', 'max:10000'],
            'available_stock' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'max_per_order' => ['nullable', 'integer', 'min:1', 'max:100'],
            'prep_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'available_from' => ['nullable', 'date'],
            'available_until' => ['nullable', 'date', 'after:available_from'],
            'dietary_tags' => ['nullable', 'array'],
            'dietary_tags.*' => ['string', Rule::in(array_keys(MenuItem::DIETARY_TAGS))],
            'allergens' => ['nullable', 'array'],
            'allergens.*' => ['string', Rule::in(array_keys(MenuItem::ALLERGENS))],
            'spice_level' => ['nullable', 'in:mild,medium,hot,extra_hot'],
            'allow_special_instructions' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'option_groups' => ['nullable', 'array', 'max:10'],
            'option_groups.*.title' => ['nullable', 'string', 'max:100'],
            'option_groups.*.mode' => ['nullable', 'in:required,optional,multi,multi_required'],
            'option_groups.*.max' => ['nullable', 'integer', 'min:1', 'max:20'],
            'option_groups.*.choices' => ['nullable', 'string', 'max:2000'],
            'photo' => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_photo' => ['nullable', 'boolean'],
            'image_position' => ['nullable', Rule::in(['50% 50%', '50% 20%', '50% 80%', '20% 50%', '80% 50%'])],
            'image_is_illustrative' => ['nullable', 'boolean'],
            'image_alt_text' => ['nullable', 'string', 'max:250'],
            'components' => ['nullable', 'array', 'max:20'],
            'components.*.menu_item_id' => ['nullable', 'string', 'max:64'],
            'components.*.quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
            'components.*.substitutes' => ['nullable', 'array'],
            'choice_groups' => ['nullable', 'array', 'max:10'],
            'choice_groups.*.title' => ['nullable', 'string', 'max:100'],
            'choice_groups.*.min' => ['nullable', 'integer', 'min:0', 'max:20'],
            'choice_groups.*.max' => ['nullable', 'integer', 'min:1', 'max:20'],
            'choice_groups.*.options' => ['nullable', 'array'],
            'add_ons' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.mimes' => 'Upload a JPG, PNG or WebP photo.',
            'photo.max' => 'Photos must be 5 MB or smaller.',
            'available_until.after' => 'The item must become unavailable after it becomes available.',
        ];
    }

    public function event(): Event
    {
        return $this->managedEvent ?? app(EventManagementService::class)->findEvent($this->user(), (string) $this->route('id'));
    }

    /** The item being edited; null when adding one. */
    public function menuItem(): ?MenuItem
    {
        return $this->editedItem;
    }
}
