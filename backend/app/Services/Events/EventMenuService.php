<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\MediaStorageService;
use App\Services\Menu\MealPackage;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A host's food menu for one of their events: adding, changing, removing and ordering its items and packages.
 * Every method looks the event up through ManageableEvents, so a user can only touch menus they may edit.
 */
final class EventMenuService
{
    public function __construct(
        private readonly ManageableEvents $events,
        private readonly MediaStorageService $media,
    ) {}

    /** @param  array<string, mixed>  $data  validated menu item fields (snake_case) */
    public function create(User $user, string $eventId, array $data): Event
    {
        $event = $this->events->find($user, $eventId);
        $data = $this->normalizeAvailability($data, $event->timezone);
        $this->assertConsistent($data);
        $data = $this->withPackageConfig($event, $data);

        // A caller may choose the new item's id (a UUID), to attach a photo to it straight after.
        $item = new MenuItem(array_merge(Arr::except($data, ['id']), [
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? ((int) $event->menuItems->max('sort_order') + 1),
        ]));
        if (isset($data['id']) && Str::isUuid((string) $data['id'])) {
            $item->id = (string) $data['id'];
        }
        $item->save();

        $this->audit($user, $event, 'menu_item_created', 'menu_items', $event->id, "Menu item '{$data['name']}' added to '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    /**
     * Starter items sent with the event form; rows without a name are skipped.
     *
     * @param  array<int|string, mixed>  $items  request input
     */
    public function createMany(User $user, string $eventId, array $items): void
    {
        foreach ($items as $index => $item) {
            if (! is_array($item) || ! filled($item['name'] ?? null)) {
                continue;
            }
            $this->create($user, $eventId, array_merge($item, [
                'sort_order' => $item['sort_order'] ?? (int) $index,
                'pricing_type' => $item['pricing_type'] ?? 'fixed',
            ]));
        }
    }

    /** @param  array<string, mixed>  $data  validated menu item fields (snake_case) */
    public function update(User $user, string $eventId, string $itemId, array $data): Event
    {
        $event = $this->events->find($user, $eventId);
        $item = $this->findItem($event, $itemId);
        $data = $this->normalizeAvailability($data, $event->timezone);
        $this->assertConsistent(array_merge($item->only(['pricing_type', 'custom_option_groups', 'custom_amount_config']), $data));
        if ($item->isPackage() || ($data['item_type'] ?? null) === 'package') {
            $data = $this->withPackageConfig($event, array_merge(['item_type' => 'package', 'package_config' => $item->package_config ?? []], $data), $item->id);
        }

        // Replacing an uploaded photo with a link (or nothing) removes the stored file
        if (array_key_exists('image_url', $data) && $data['image_url'] !== $item->image_url && $item->image_path) {
            $this->media->delete($item->image_path);
            $this->media->deleteVariants($item->image_variants);
            $data['image_path'] = null;
            $data['image_variants'] = null;
        }

        $item->fill($data)->save();
        $this->audit($user, $event, 'menu_item_updated', 'menu_items', $item->id, "Menu item '{$item->name}' updated on '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    /** Soft delete: past orders keep their frozen item snapshots. */
    public function delete(User $user, string $eventId, string $itemId): Event
    {
        $event = $this->events->find($user, $eventId);
        $item = $this->findItem($event, $itemId);

        if ($event->status === 'published' && $event->menuItems->count() <= 1) {
            throw new \InvalidArgumentException('A published event needs at least one menu item. Unpublish it first.');
        }
        // A package is built from the event's items; removing one it uses would leave the package unorderable.
        $usedBy = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('item_type', 'package')->whereNull('deleted_at')
            ->get()->first(fn (MenuItem $package) => str_contains((string) json_encode($package->package_config), '"'.$item->id.'"'));
        if ($usedBy && $usedBy->id !== $item->id) {
            throw new \InvalidArgumentException("'{$item->name}' is part of the '{$usedBy->name}' package. Remove it from the package first.");
        }

        $item->delete();
        $this->audit($user, $event, 'menu_item_deleted', 'menu_items', $item->id, "Menu item '{$item->name}' removed from '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    /**
     * Puts the event's menu in the given order (menu item ids, first to last). Ids not on this event are ignored;
     * items left out keep their place after the listed ones.
     *
     * @param  array<int, mixed>  $orderedIds
     */
    public function reorder(User $user, string $eventId, array $orderedIds): Event
    {
        $event = $this->events->find($user, $eventId);
        $items = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $ordered = collect($orderedIds)->map(fn ($id) => (string) $id)->filter(fn ($id) => $items->has($id))->unique()->values();
        $ordered = $ordered->merge($items->keys()->diff($ordered))->values();

        DB::transaction(function () use ($ordered, $items): void {
            foreach ($ordered as $position => $id) {
                if ((int) $items[$id]->sort_order !== $position) {
                    $items[$id]->forceFill(['sort_order' => $position])->save();
                }
            }
        });
        $this->audit($user, $event, 'menu_reordered', 'events', $event->id, "Menu order changed on '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    /**
     * Checks starter items before anything is saved, so a bad row fails the whole form.
     *
     * @param  array<int|string, mixed>  $items  request input
     */
    public function assertAllConsistent(array $items): void
    {
        foreach ($items as $item) {
            if (is_array($item) && filled($item['name'] ?? null)) {
                $this->assertConsistent($item);
            }
        }
    }

    /**
     * Customizable items need at least one option group; custom-amount items need a sane min/max range.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertConsistent(array $data): void
    {
        $type = $data['pricing_type'] ?? 'fixed';

        if ($type === 'customizable' && empty($data['custom_option_groups'])) {
            throw new \InvalidArgumentException('Customizable items need at least one option group.');
        }

        if ($type === 'custom_amount') {
            $config = $data['custom_amount_config'] ?? null;
            if (! is_array($config)) {
                throw new \InvalidArgumentException('Custom-amount items need minimum and maximum amounts.');
            }
            foreach (['USD', 'JMD'] as $currency) {
                $min = (float) ($config["min{$currency}"] ?? 0);
                $max = (float) ($config["max{$currency}"] ?? 0);
                if ($min <= 0 || $max < $min) {
                    throw new \InvalidArgumentException("Custom-amount range in {$currency} must have a positive minimum no larger than the maximum.");
                }
            }
        }
    }

    /**
     * The host editor submits datetime-local values in the event's timezone; store them canonically in UTC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeAvailability(array $data, ?string $timezone): array
    {
        foreach (['available_from', 'available_until'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                $data[$field] = Carbon::parse((string) $data[$field], $timezone ?: config('app.timezone'))->utc();
            }
        }

        return $data;
    }

    /**
     * A package's definition, checked against the event's own items (MealPackage::normalizeConfig). A package is
     * sold at its fixed price; a package cannot contain another package or itself.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withPackageConfig(Event $event, array $data, ?string $selfId = null): array
    {
        if (($data['item_type'] ?? 'item') !== 'package') {
            unset($data['package_config']);

            return $data;
        }
        $config = MealPackage::normalizeConfig((array) ($data['package_config'] ?? []), $event);
        if ($selfId !== null && str_contains((string) json_encode($config), '"'.$selfId.'"')) {
            throw new \InvalidArgumentException('A package cannot contain itself.');
        }
        $data['package_config'] = $config;
        $data['pricing_type'] = 'fixed';
        $data['custom_option_groups'] = null;

        return $data;
    }

    private function findItem(Event $event, string $itemId): MenuItem
    {
        $item = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereKey($itemId)->first();
        if (! $item) {
            throw (new ModelNotFoundException('Menu item not found.'))->setModel(MenuItem::class);
        }

        return $item;
    }

    private function audit(User $user, Event $event, string $action, string $entity, string $targetId, string $details): void
    {
        AuditLogService::log(action: $action, targetEntity: $entity, targetId: $targetId, details: $details,
            actor: $user, organizerId: (string) $event->organizer_id, eventId: (string) $event->id);
    }
}
