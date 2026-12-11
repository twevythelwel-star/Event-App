@extends('layouts.app')

@section('title', 'Food inventory — ' . $event->title . ' — EventBite')
@section('page-title', 'Food inventory & demand')

@section('content')
<div class="eb-stack iu-gap-var-layout-section-gap">
    <x-page-header title="Food inventory &amp; demand" :badge="$event->title"
                   description="Ingredient stock, recipes, costs, waste and predicted meal demand. Estimates guide planning — checkout stock limits still decide what can be sold.">
        <x-button variant="secondary" size="sm" :href="route('events.menu-studio', $event->id)">Menu studio</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.events.emergency', $event->id)">Emergency</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

    @if($lowStock->isNotEmpty())
        <x-alert type="warning" title="Low stock">
            {{ $lowStock->pluck('name')->implode(', ') }} — at or below reorder threshold. Restock before service.
        </x-alert>
    @endif

    {{-- Predictive demand --}}
    @if($demand)
    <section class="eb-panel card" aria-labelledby="demand-heading">
        <div class="eb-card-header card-header">
            <div><h2 id="demand-heading" class="eb-card-title card-title">Predicted food demand</h2>
            <p class="eb-card-subtitle card-subtitle">
                Based on {{ $demand[0]['tickets_sold'] }} settled tickets and a {{ rtrim(rtrim(number_format($demand[0]['attach_rate'] * 100, 0), '0'), '.') }}% food attach rate.
                Ranges widen when sales history is thin — treat as planning guidance, not a guarantee.
            </p></div>
        </div>
        <x-data-table caption="Predicted demand per menu item" :columns="['Item', 'Sold', 'Awaiting pickup', 'Expected extra', 'Likely range', 'Confidence']">
            @foreach($demand as $d)
                <tr>
                    <td>{{ $d['item']->name }}</td>
                    <td>{{ $d['sold'] }}</td>
                    <td>{{ $d['uncollected'] }}</td>
                    <td><strong>{{ $d['expected_extra'] }}</strong></td>
                    <td>{{ $d['range'][0] }}–{{ $d['range'][1] }}</td>
                    <td><span class="eb-badge {{ $d['confidence'] === 'high' ? 'eb-badge-success' : ($d['confidence'] === 'medium' ? 'eb-badge-warning' : 'eb-badge-neutral') }}">{{ ucfirst($d['confidence']) }}</span></td>
                </tr>
            @endforeach
        </x-data-table>
        <p class="eb-help-text eb-mt-3">
            Recommended prep ≈ sold + top of range. These figures never reserve stock — dishes can still sell out at their menu stock limit.
        </p>
    </section>
    @endif

    <div class="eb-grid-2">
        {{-- Ingredients --}}
        <section class="eb-panel card" aria-labelledby="ingredients-heading">
            <div class="eb-card-header card-header"><div><h2 id="ingredients-heading" class="eb-card-title card-title">Ingredients</h2>
            <p class="eb-card-subtitle card-subtitle">On-hand quantities update with fulfilled portions, stock returns, purchases, adjustments and recorded waste.</p></div></div>

            <form method="POST" action="{{ route('host.events.inventory.ingredients.store', $event->id) }}" class="eb-grid-2 iu-gap-var-space-2 iu-margin-bottom-var-space-4">
                @csrf
                <x-form-field name="name" label="Ingredient" :value="old('name')" placeholder="e.g. Chicken thigh" required />
                <x-form-field name="unit" label="Unit" type="select" :options="['g' => 'Grams (g)', 'kg' => 'Kilograms (kg)', 'ml' => 'Millilitres (ml)', 'l' => 'Litres (l)', 'pcs' => 'Pieces']" value="g" required />
                <x-form-field name="stock_quantity" label="On hand" type="number" step="0.001" :value="old('stock_quantity', 0)" />
                <x-form-field name="low_stock_threshold" label="Low-stock alert at" type="number" step="0.001" :value="old('low_stock_threshold')" />
                <x-form-field name="unit_cost" label="Cost per unit ($)" type="number" step="0.01" :value="old('unit_cost')" />
                <div class="iu-display-flex iu-align-items-flex-end"><button class="eb-btn eb-btn-primary iu-width-100" type="submit">Add ingredient</button></div>
            </form>

            <x-data-table caption="Ingredient stock" :columns="['Ingredient', 'On hand', 'Alert at', 'Cost/unit', 'Status', 'Movement']">
                @forelse($ingredients as $ing)
                    <tr>
                        <td>{{ $ing->name }} <span class="eb-help-text">({{ $ing->unit }})</span></td>
                        <td>{{ rtrim(rtrim(number_format((float) $ing->stock_quantity, 3), '0'), '.') }}</td>
                        <td>{{ $ing->low_stock_threshold !== null ? rtrim(rtrim(number_format((float) $ing->low_stock_threshold, 3), '0'), '.') : '—' }}</td>
                        <td>{{ $ing->unit_cost_minor !== null ? '$'.number_format($ing->unit_cost_minor / 100, 2) : '—' }}</td>
                        <td><span class="eb-badge {{ $ing->isLow() ? 'eb-badge-warning' : 'eb-badge-success' }}">{{ $ing->isLow() ? 'Low' : 'OK' }}</span></td>
                        <td>
                            <form method="POST" action="{{ route('host.events.inventory.movement', [$event->id, $ing->id]) }}" class="eb-cluster iu-gap-var-space-1">
                                @csrf
                                <input type="hidden" name="kind" value="purchase">
                                <input class="iu-width-5rem" type="number" name="quantity" min="0.001" step="0.001" placeholder="Qty" aria-label="Quantity" required>
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Restock</button>
                            </form>
                            <form method="POST" action="{{ route('host.events.inventory.movement', [$event->id, $ing->id]) }}" class="eb-cluster iu-gap-var-space-1 iu-margin-top-var-space-1">
                                @csrf
                                <input type="hidden" name="kind" value="waste">
                                <input class="iu-width-5rem" type="number" name="quantity" min="0.001" step="0.001" placeholder="Qty" aria-label="Waste quantity" required>
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Waste</button>
                            </form>
                            <form method="POST" action="{{ route('host.events.inventory.movement', [$event->id, $ing->id]) }}" class="eb-cluster iu-gap-var-space-1 iu-margin-top-var-space-1">
                                @csrf
                                <input type="hidden" name="kind" value="adjustment">
                                <select name="direction" aria-label="Adjustment direction"><option value="up">Increase</option><option value="down">Decrease</option></select>
                                <input class="iu-width-5rem" type="number" name="quantity" min="0.001" step="0.001" placeholder="Qty" aria-label="Adjustment quantity" required>
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Adjust</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-empty-state icon="inventory" title="No ingredients yet" description="Add ingredients, then link them to menu items as recipes." /></td></tr>
                @endforelse
            </x-data-table>
        </section>

        {{-- Recipes --}}
        <section class="eb-panel card" aria-labelledby="recipes-heading">
            <div class="eb-card-header card-header"><div><h2 id="recipes-heading" class="eb-card-title card-title">Recipes</h2>
            <p class="eb-card-subtitle card-subtitle">Quantities consumed per item fulfilled. Optional substitute covers a stock-out.</p></div></div>

            <form method="POST" action="{{ route('host.events.inventory.recipes.store', $event->id) }}" class="eb-stack iu-gap-var-space-2 iu-margin-bottom-var-space-4">
                @csrf
                <x-form-field name="menu_item_id" label="Menu item" type="select" :options="$menuItems->pluck('name', 'id')" required />
                <x-form-field name="ingredient_id" label="Ingredient" type="select" :options="$ingredients->pluck('name', 'id')" required />
                <x-form-field name="quantity_per_unit" label="Amount per item sold" type="number" step="0.001" min="0.001" required />
                <x-form-field name="substitute_ingredient_id" label="Substitute if out (optional)" type="select" :options="['' => '— none —'] + $ingredients->pluck('name', 'id')->all()" />
                <button class="eb-btn eb-btn-primary" type="submit">Save recipe line</button>
            </form>

            <x-data-table caption="Recipe lines" :columns="['Dish', 'Ingredient', 'Per item', 'Substitute', '']">
                @forelse($recipes as $r)
                    <tr>
                        <td>{{ $r->menuItem?->name }}</td>
                        <td>{{ $r->ingredient?->name }} <span class="eb-help-text">({{ $r->ingredient?->unit }})</span></td>
                        <td>{{ rtrim(rtrim(number_format((float) $r->quantity_per_unit, 3), '0'), '.') }}</td>
                        <td>{{ $r->substitute?->name ?? '—' }}</td>
                        <td>
                            <form method="POST" action="{{ route('host.events.inventory.recipes.delete', [$event->id, $r->id]) }}" data-confirm="Remove this recipe line?">
                                @csrf @method('DELETE')
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Remove</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><x-empty-state icon="clipboard" title="No recipes yet" description="Link ingredients to dishes so sales draw down stock automatically." /></td></tr>
                @endforelse
            </x-data-table>
        </section>
    </div>

    {{-- Movements --}}
    <section class="eb-panel card" aria-labelledby="wastage-heading">
        <div class="eb-card-header card-header"><div><h2 id="wastage-heading" class="eb-card-title card-title">Recorded ingredient wastage</h2>
        <p class="eb-card-subtitle card-subtitle">Wastage is based on recorded ingredient waste entries, separate from uncollected orders.</p></div></div>
        <x-data-table caption="Wasted ingredients" :columns="['Ingredient', 'Quantity', 'Unit']">
            @forelse($wastage as $waste)
                <tr><td>{{ $waste['name'] }}</td><td>{{ rtrim(rtrim(number_format($waste['quantity'], 3), '0'), '.') }}</td><td>{{ $waste['unit'] }}</td></tr>
            @empty
                <tr><td colspan="3"><x-empty-state icon="inventory" title="No recorded wastage" description="Record spoiled or discarded stock to include it here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Movements --}}
    <section class="eb-panel card" aria-labelledby="movements-heading">
        <div class="eb-card-header card-header"><div><h2 id="movements-heading" class="eb-card-title card-title">Stock ledger</h2>
        <p class="eb-card-subtitle card-subtitle">Every change is recorded: sales, refund returns, purchases, waste and adjustments.</p></div></div>
        <x-data-table caption="Ingredient stock movements" :columns="['When', 'Ingredient', 'Change', 'Reason', 'Note']">
            @forelse($movements as $m)
                <tr>
                    <td>{{ $m->created_at->diffForHumans() }}</td>
                    <td>{{ $m->ingredient?->name }}</td>
                    <td style="{{ (float) $m->delta < 0 ? 'color: var(--color-danger-text, #dc2626);' : '' }}">{{ (float) $m->delta > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $m->delta, 3), '0'), '.') }} {{ $m->ingredient?->unit }}</td>
                    <td>{{ $m->reasonLabel() }}</td>
                    <td>{{ $m->note ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5"><x-empty-state icon="clipboard" title="No movements yet" description="Sales and stock entries appear here automatically." /></td></tr>
            @endforelse
        </x-data-table>
    </section>
</div>
@endsection
