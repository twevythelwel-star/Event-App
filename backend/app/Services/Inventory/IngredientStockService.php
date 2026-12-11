<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Event;
use App\Models\Ingredient;
use App\Models\IngredientStockMovement;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ingredient-level stock: recipes deduct raw materials when food is handed over,
 * every change is a signed ledger movement, and low stock is surfaced for
 * planning. Mutations must share the transaction that changes fulfillment.
 */
final class IngredientStockService
{
    /** Deduct recipe quantities for `$units` handed over from a menu item. */
    public function consumeForUnits(MenuItem $menuItem, int $units, ?string $orderId = null, ?int $userId = null): void
    {
        if ($units <= 0) {
            return;
        }
        $recipes = MenuItemIngredient::where('menu_item_id', $menuItem->id)
            ->with('ingredient')->get();
        foreach ($recipes as $recipe) {
            $this->move($recipe->ingredient, -(float) $recipe->quantity_per_unit * $units, 'order_sale', $orderId, null, $userId);
        }
    }

    /** Consume only newly handed-over units, so retries and reversals cannot deduct twice. */
    public function consumeForHandover(OrderItem $item, int $units, string $orderId, ?int $userId = null): void
    {
        if ($units <= 0 || $item->menu_item_id === null || $item->line_type === OrderItem::PACKAGE) {
            return;
        }

        $menuItem = MenuItem::withoutGlobalScopes()->whereKey($item->menu_item_id)->first();
        if ($menuItem) {
            $this->consumeForUnits($menuItem, $units, $orderId, $userId);
        }
    }

    /** Return ingredient quantities for refunded/cancelled unused portions. */
    public function restoreForUnits(MenuItem $menuItem, int $units, ?string $orderId = null, ?int $userId = null): void
    {
        if ($units <= 0) {
            return;
        }
        foreach (MenuItemIngredient::where('menu_item_id', $menuItem->id)->with('ingredient')->get() as $recipe) {
            $this->move($recipe->ingredient, (float) $recipe->quantity_per_unit * $units, 'refund_return', $orderId, null, $userId);
        }
    }

    /** Manual stock change: purchase (+), waste (− via reason), or adjustment (signed delta). */
    public function record(string $ingredientId, float $delta, string $reason, ?string $note, ?int $userId): IngredientStockMovement
    {
        return DB::transaction(function () use ($ingredientId, $delta, $reason, $note, $userId): IngredientStockMovement {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();

            return $this->move($ingredient, $delta, $reason, null, $note, $userId);
        });
    }

    /** @return Collection<int, Ingredient> ingredients used by this event's menu that are at/below threshold */
    public function lowStockForEvent(Event $event): Collection
    {
        return Ingredient::where('event_id', $event->id)->where('is_active', true)->get()
            ->filter(fn (Ingredient $i) => $i->isLow())->sortBy('name')->values();
    }

    /** Recipe cost of one menu item in minor units (null when any ingredient lacks a cost). */
    public function recipeCostMinor(MenuItem $item): ?int
    {
        $recipes = MenuItemIngredient::where('menu_item_id', $item->id)->with('ingredient')->get();
        if ($recipes->isEmpty()) {
            return null;
        }
        $total = 0;
        foreach ($recipes as $r) {
            $cost = $r->ingredient?->unit_cost_minor;
            if ($cost === null || $r->ingredient->currency !== $item->currency) {
                return null;
            }
            $total += (int) round($cost * (float) $r->quantity_per_unit);
        }

        return $total;
    }

    /**
     * Recorded waste movement total, in the ingredient's unit, for an event.
     *
     * @return list<array{ingredient_id: string, name: string, unit: string, quantity: float}>
     */
    public function wastageForEvent(Event $event): array
    {
        return IngredientStockMovement::query()->join('ingredients', 'ingredients.id', '=', 'ingredient_stock_movements.ingredient_id')
            ->where('ingredients.event_id', $event->id)
            ->where('ingredient_stock_movements.reason', 'waste')
            ->groupBy('ingredients.id', 'ingredients.name', 'ingredients.unit')
            ->selectRaw('ingredients.id, ingredients.name, ingredients.unit, SUM(ABS(ingredient_stock_movements.delta)) as quantity')
            ->orderBy('ingredients.name')->toBase()->get()->map(fn ($row): array => [
                'ingredient_id' => $row->id,
                'name' => $row->name,
                'unit' => $row->unit,
                'quantity' => (float) $row->quantity,
            ])->values()->all();
    }

    private function move(?Ingredient $ingredient, float $delta, string $reason, ?string $orderId, ?string $note, ?int $userId): ?IngredientStockMovement
    {
        if (! $ingredient || $delta == 0.0) {
            return null;
        }
        $locked = Ingredient::whereKey($ingredient->id)->lockForUpdate()->first();
        if (! $locked) {
            return null;
        }
        $nextQuantity = (float) $locked->stock_quantity + $delta;
        if ($nextQuantity < 0) {
            throw new \InvalidArgumentException("This movement would reduce {$locked->name} stock below zero.");
        }
        $locked->stock_quantity = $nextQuantity;
        $locked->save();

        return IngredientStockMovement::create([
            'ingredient_id' => $locked->id,
            'delta' => $delta,
            'reason' => $reason,
            'order_id' => $orderId,
            'note' => $note,
            'created_by' => $userId,
        ]);
    }
}
