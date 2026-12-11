<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Ingredient;
use App\Models\IngredientStockMovement;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Services\EventManagementService;
use App\Services\Food\FoodDemandService;
use App\Services\Inventory\IngredientStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Per-event ingredient inventory: stock on hand, recipes, cost basis,
 * waste tracking, low-stock alerts and the predictive food-demand forecast.
 * Ingredient stock is planning data — MenuItem::available_stock remains the
 * hard gate that decides what can actually be sold.
 */
class HostInventoryController extends Controller
{
    public function index(Request $request, string $event): View
    {
        $eventModel = $this->event($request, $event);

        $ingredients = Ingredient::where('event_id', $eventModel->id)->orderBy('name')->get();
        $recipes = MenuItemIngredient::whereIn('menu_item_id', MenuItem::withoutGlobalScopes()
            ->where('event_id', $eventModel->id)->select('id'))
            ->with(['menuItem:id,name', 'ingredient', 'substitute'])->get();
        $movements = IngredientStockMovement::whereIn('ingredient_id', $ingredients->pluck('id'))
            ->with('ingredient:id,name,unit')->latest('created_at')->limit(40)->get();
        $menuItems = MenuItem::withoutGlobalScopes()->where('event_id', $eventModel->id)
            ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency']);

        return view('host.event-inventory', [
            'event' => $eventModel,
            'ingredients' => $ingredients,
            'lowStock' => app(IngredientStockService::class)->lowStockForEvent($eventModel),
            'recipes' => $recipes,
            'movements' => $movements,
            'menuItems' => $menuItems,
            'demand' => app(FoodDemandService::class)->forEvent($eventModel),
            'wastage' => app(IngredientStockService::class)->wastageForEvent($eventModel),
        ]);
    }

    public function storeIngredient(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'unit' => ['required', Rule::in(['g', 'kg', 'ml', 'l', 'pcs'])],
            'stock_quantity' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'low_stock_threshold' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ]);

        $currency = $eventModel->currency ?: 'USD';
        Ingredient::create([
            'organizer_id' => $eventModel->organizer_id,
            'event_id' => $eventModel->id,
            'name' => trim($data['name']),
            'unit' => $data['unit'],
            'stock_quantity' => $data['stock_quantity'] ?? 0,
            'low_stock_threshold' => $data['low_stock_threshold'] ?? null,
            'unit_cost_minor' => isset($data['unit_cost']) ? (int) round(((float) $data['unit_cost']) * 100) : null,
            'currency' => $currency,
        ]);

        return back()->with('status', 'Ingredient added.');
    }

    public function recordMovement(Request $request, string $event, string $ingredient): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $row = Ingredient::where('event_id', $eventModel->id)->findOrFail($ingredient);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['purchase', 'waste', 'adjustment'])],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $delta = match ($data['kind']) {
            'purchase' => (float) $data['quantity'],
            'waste' => -(float) $data['quantity'],
            'adjustment' => $request->input('direction') === 'down' ? -(float) $data['quantity'] : (float) $data['quantity'],
        };

        app(IngredientStockService::class)->record(
            (string) $row->id, $delta, $data['kind'], $data['note'] ?? null, $request->user()->id
        );

        return back()->with('status', 'Stock updated.');
    }

    public function storeRecipe(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'menu_item_id' => ['required', 'string', 'max:64'],
            'ingredient_id' => ['required', 'uuid'],
            'quantity_per_unit' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'substitute_ingredient_id' => ['nullable', 'uuid', 'different:ingredient_id'],
        ]);

        // Both sides must belong to this event — no cross-event recipe links.
        $itemOk = MenuItem::withoutGlobalScopes()->where('id', $data['menu_item_id'])->where('event_id', $eventModel->id)->exists();
        $ingOk = Ingredient::where('id', $data['ingredient_id'])->where('event_id', $eventModel->id)->exists();
        $subOk = ! filled($data['substitute_ingredient_id'] ?? null)
            || Ingredient::where('id', $data['substitute_ingredient_id'])->where('event_id', $eventModel->id)->exists();
        abort_unless($itemOk && $ingOk && $subOk, 422);

        MenuItemIngredient::updateOrCreate(
            ['menu_item_id' => $data['menu_item_id'], 'ingredient_id' => $data['ingredient_id']],
            [
                'quantity_per_unit' => $data['quantity_per_unit'],
                'substitute_ingredient_id' => $data['substitute_ingredient_id'] ?? null,
            ]
        );

        return back()->with('status', 'Recipe saved.');
    }

    public function deleteRecipe(Request $request, string $event, string $recipe): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $row = MenuItemIngredient::whereKey($recipe)
            ->whereIn('menu_item_id', MenuItem::withoutGlobalScopes()->where('event_id', $eventModel->id)->select('id'))
            ->firstOrFail();
        $row->delete();

        return back()->with('status', 'Recipe removed.');
    }

    private function event(Request $request, string $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), $event);
    }
}
