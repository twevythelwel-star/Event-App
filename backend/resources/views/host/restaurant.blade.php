@extends('layouts.app')

@section('title', 'Restaurant profile — EventBite')
@section('page-title', 'Restaurant profile')

@section('content')
@php
    $h = fn (string $day) => $profile->hours[$day] ?? null;
    $modeLabels = ['pickup' => 'Pickup', 'delivery' => 'Delivery', 'preorder' => 'Preorder'];
    $dayLabels = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
    $isHomeBased = $businessType?->isHomeBased() ?? false;
@endphp
<div class="eb-stack iu-gap-var-layout-section-gap">
    <x-page-header title="Restaurant profile" badge="{{ $businessType?->label() ?? 'Food business' }}"
                   description="Your restaurant's own public page — story, hours, location, ordering, menu, promotions and photos.">
        <x-button variant="secondary" size="sm" :href="$publicUrl" target="_blank">View public page</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.dashboard')">Dashboard</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error"><ul class="iu-margin-4px-0-0 iu-padding-left-1-1rem">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif

    @if($isHomeBased)
        <x-alert type="info">This is a home-based food business: your street address is never shown publicly unless you deliberately enable "Show my street address" below. City and region are always safe to display.</x-alert>
    @endif

    {{-- Business identity --}}
    <section class="eb-panel card" aria-labelledby="identity-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="identity-heading" class="eb-card-title card-title">Business identity</h2>
            <p class="eb-card-subtitle card-subtitle">Name, story, cuisine and verification shown at the top of your public page.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.profile', $organizer->id) }}" class="eb-stack iu-gap-var-space-3">
            @csrf
            <div class="eb-grid-2">
                <x-form-field name="tagline" label="Tagline" :value="old('tagline', $profile->tagline)" maxlength="160" placeholder="e.g. Jamaican soul food, cooked slow" />
                <x-form-field name="cuisine_focus" label="Cuisine focus" :value="old('cuisine_focus', $profile->cuisine_focus)" maxlength="120" placeholder="e.g. Jamaican, soul food, vegan" />
            </div>
            <x-form-field name="story" type="textarea" label="Food story" :rows="5" :value="old('story', $profile->story)"
                          help="Your culture, traditions and recipes — what makes your food yours." />
            <div class="eb-grid-3">
                <x-form-field name="year_established" label="Year established" type="number" min="1900" :value="old('year_established', $profile->year_established)" />
                <x-form-field name="food_permit_reference" label="Food permit / licence reference" :value="old('food_permit_reference', $profile->food_permit_reference)" maxlength="120"
                              help="Shown as 'permit on file' — never the permit number itself." />
                <x-form-field name="country_code" label="Country" :value="old('country_code', $profile->country_code)" maxlength="2" />
            </div>
            <x-form-field type="checkbox" name="is_published" label="Show this restaurant profile publicly" :checked="old('is_published', $profile->is_published ?? true)" />
            <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save identity</button></div>
        </form>
    </section>

    {{-- Hours --}}
    <section class="eb-panel card" aria-labelledby="hours-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="hours-heading" class="eb-card-title card-title">Operating hours</h2>
            <p class="eb-card-subtitle card-subtitle">Leave a day blank to hide it; tick Closed for days you do not open.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.profile', $organizer->id) }}" class="eb-stack iu-gap-var-space-3">
            @csrf
            <div class="eb-grid-2">
                @foreach($days as $day)
                    @php($entry = $h($day))
                    <fieldset class="eb-panel iu-padding-var-space-3" style="border:1px solid var(--color-border, #cbd5e1);">
                        <legend class="eb-label">{{ $dayLabels[$day] }}</legend>
                        <label class="iu-display-flex iu-align-items-center iu-gap-2 iu-font-size-0-88rem iu-margin-bottom-var-space-2">
                            <input type="checkbox" name="hours[{{ $day }}][closed]" value="1" @checked(!empty($entry['closed']))> Closed
                        </label>
                        <div class="eb-grid-2 iu-gap-var-space-2">
                            <label class="eb-label" style="font-size:0.8rem;">Opens
                                <input type="time" name="hours[{{ $day }}][open]" class="eb-input" value="{{ $entry['open'] ?? '' }}">
                            </label>
                            <label class="eb-label" style="font-size:0.8rem;">Closes
                                <input type="time" name="hours[{{ $day }}][close]" class="eb-input" value="{{ $entry['close'] ?? '' }}">
                            </label>
                        </div>
                    </fieldset>
                @endforeach
            </div>
            <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save hours</button></div>
        </form>
    </section>

    {{-- Location & ordering --}}
    <section class="eb-panel card" aria-labelledby="location-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="location-heading" class="eb-card-title card-title">Location &amp; ordering</h2>
            <p class="eb-card-subtitle card-subtitle">Where customers find you and how they can order.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.profile', $organizer->id) }}" class="eb-stack iu-gap-var-space-3">
            @csrf
            <div class="eb-grid-2">
                <x-form-field name="street_address" label="Street address" :value="old('street_address', $profile->street_address)" maxlength="190" />
                <x-form-field name="address_line2" label="Address line 2" :value="old('address_line2', $profile->address_line2)" maxlength="190" />
                <x-form-field name="city" label="City / town" :value="old('city', $profile->city)" maxlength="80" />
                <x-form-field name="region" label="State / parish / region" :value="old('region', $profile->region)" maxlength="80" />
                <x-form-field name="postal_code" label="Postal code" :value="old('postal_code', $profile->postal_code)" maxlength="20" />
            </div>
            <x-form-field type="checkbox" name="show_address" label="Show my street address publicly"
                          :checked="old('show_address', $profile->show_address)"
                          help="Off by default. City and region are shown either way; the street address only appears when you enable this." />
            <fieldset>
                <legend class="eb-label">Ordering options</legend>
                <div class="eb-cluster iu-gap-var-space-4">
                    @foreach($orderingModes as $mode)
                        <label class="iu-display-flex iu-align-items-center iu-gap-2 iu-font-size-0-9rem">
                            <input type="checkbox" name="ordering_modes[]" value="{{ $mode }}" @checked(in_array($mode, old('ordering_modes', $profile->ordering_modes ?? []), true))>
                            {{ $modeLabels[$mode] ?? ucfirst($mode) }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <x-form-field name="pickup_instructions" type="textarea" label="Pickup instructions" :rows="2" :value="old('pickup_instructions', $profile->pickup_instructions)" placeholder="e.g. Come to the side door, ask for the fry station" />
            <x-form-field name="delivery_notes" type="textarea" label="Delivery notes" :rows="2" :value="old('delivery_notes', $profile->delivery_notes)" placeholder="e.g. Delivery within 5 km, minimum order $25" />
            <x-form-field name="preorder_note" type="textarea" label="Preorder note" :rows="2" :value="old('preorder_note', $profile->preorder_note)" placeholder="e.g. Preorders accepted until 6pm the day before" />
            <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save location &amp; ordering</button></div>
        </form>
    </section>

    {{-- Menu --}}
    <section class="eb-panel card" aria-labelledby="menu-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="menu-heading" class="eb-card-title card-title">Menu</h2>
            <p class="eb-card-subtitle card-subtitle">Your standing menu — meals, prices, portions and dietary tags.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.menu.store', $organizer->id) }}" enctype="multipart/form-data" class="eb-grid-3 iu-gap-var-space-3 iu-margin-bottom-var-space-4">
            @csrf
            <x-form-field name="name" label="Dish name" :value="old('name')" maxlength="160" required />
            <x-form-field name="price" label="Price" type="number" step="0.01" min="0" :value="old('price')" required help="In {{ $organizer->default_currency ?: 'USD' }}." />
            <x-form-field name="category" label="Category" :value="old('category', 'Mains')" maxlength="60" placeholder="Mains, Sides, Drinks…" />
            <x-form-field name="portion_size" label="Portion size" :value="old('portion_size')" maxlength="80" placeholder="e.g. 1 lb, serves 2" />
            <x-form-field name="sort_order" label="Sort order" type="number" min="0" :value="old('sort_order', 0)" />
            <div class="eb-field"><label class="eb-label" for="menu-photo-new">Photo (optional)</label>
                <input id="menu-photo-new" type="file" name="photo" class="eb-input" accept=".jpg,.jpeg,.png,.webp"></div>
            <div class="iu-grid-column-1-1">
                <span class="eb-label">Dietary tags</span>
                <div class="eb-cluster iu-gap-var-space-3 iu-flex-wrap-wrap">
                    @foreach($dietaryTags as $tag)
                        <label class="iu-display-flex iu-align-items-center iu-gap-2 iu-font-size-0-88rem">
                            <input type="checkbox" name="dietary_tags[]" value="{{ $tag }}" @checked(in_array($tag, old('dietary_tags', []), true))>
                            {{ str_replace('_', ' ', ucfirst($tag)) }}
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="iu-grid-column-1-1"><x-form-field name="description" label="Description (optional)" type="textarea" :rows="2" :value="old('description')" /></div>
            <div class="iu-grid-column-1-1"><x-form-field name="options_text" label="Extras customers can add (optional)" type="textarea" :rows="2" :value="old('options_text')"
                help="One per line: Name | price — e.g. &quot;Extra jerk sauce | 1.50&quot;." /></div>
            <div class="iu-grid-column-1-1"><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Add to menu</button></div>
        </form>

        <x-data-table caption="Menu items" :columns="['Dish', 'Category', 'Price', 'Tags', 'Status', 'Actions']">
            @forelse($menuItems as $item)
                <tr>
                    <td><strong>{{ $item->name }}</strong>@if($item->description)<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($item->description, 90) }}</div>@endif
                        @if($item->hasPhoto())<div class="eb-help-text">Photo attached</div>@endif</td>
                    <td>{{ $item->category }}</td>
                    <td>{{ $item->formattedPrice() }}</td>
                    <td class="eb-help-text">{{ implode(', ', array_map(fn ($t) => str_replace('_', ' ', $t), (array) $item->dietary_tags)) ?: '—' }}</td>
                    <td><span class="eb-badge {{ $item->is_active ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $item->is_active ? 'On menu' : 'Hidden' }}</span></td>
                    <td>
                        <div class="eb-cluster iu-gap-var-space-2">
                            <details>
                                <summary class="eb-btn eb-btn-ghost eb-btn-sm" style="display:inline-block;cursor:pointer;">Edit</summary>
                                <form method="POST" action="{{ route('host.restaurant.menu.update', [$organizer->id, $item->id]) }}" enctype="multipart/form-data" class="eb-stack iu-gap-var-space-2 iu-margin-top-var-space-2" style="min-width:280px;">
                                    @csrf
                                    <x-form-field name="name" label="Dish name" :value="$item->name" maxlength="160" required />
                                    <x-form-field name="price" label="Price" type="number" step="0.01" min="0" :value="$item->price_minor / 100" required />
                                    <x-form-field name="category" label="Category" :value="$item->category" maxlength="60" />
                                    <x-form-field name="portion_size" label="Portion size" :value="$item->portion_size" maxlength="80" />
                                    <x-form-field name="description" label="Description" type="textarea" :rows="2" :value="$item->description" />
                                    <x-form-field name="options_text" label="Extras" type="textarea" :rows="2"
                                        :value="collect((array) $item->options)->map(fn ($o) => ($o['name'] ?? '').' | '.number_format(((int) ($o['price_minor'] ?? 0)) / 100, 2, '.', ''))->implode(\"\n\")"
                                        help="One per line: Name | price." />
                                    <label class="eb-label" for="menu-photo-{{ $item->id }}">Replace photo (optional)</label>
                                    <input id="menu-photo-{{ $item->id }}" type="file" name="photo" class="eb-input" accept=".jpg,.jpeg,.png,.webp">
                                    <x-form-field type="checkbox" name="is_active" label="Show on menu" :checked="$item->is_active" />
                                    <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Save item</button>
                                </form>
                            </details>
                            <form method="POST" action="{{ route('host.restaurant.menu.destroy', [$organizer->id, $item->id]) }}" onsubmit="return confirm('Remove this dish from the menu?');">@csrf @method('DELETE')
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Remove</button></form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6"><x-empty-state icon="utensils" title="No menu items yet" description="Add your first dish above." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Promotions --}}
    <section class="eb-panel card" aria-labelledby="promos-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="promos-heading" class="eb-card-title card-title">Promotions</h2>
            <p class="eb-card-subtitle card-subtitle">Specials, discounts and deals shown on your public page.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.promotions.store', $organizer->id) }}" class="eb-grid-3 iu-gap-var-space-3 iu-margin-bottom-var-space-4">
            @csrf
            <x-form-field name="title" label="Promotion title" :value="old('title')" maxlength="160" required placeholder="e.g. Friday fish fry special" />
            <x-form-field name="promo_label" label="Badge label" :value="old('promo_label')" maxlength="80" placeholder="e.g. 20% off" />
            <x-form-field name="starts_on" label="Starts" type="date" :value="old('starts_on')" />
            <x-form-field name="ends_on" label="Ends" type="date" :value="old('ends_on')" />
            <fieldset class="iu-grid-column-1-1">
                <legend class="eb-label">Runs on <span class="eb-help-text">(leave all unticked for every day)</span></legend>
                <div class="eb-cluster iu-gap-var-space-3 iu-flex-wrap-wrap">
                    @foreach(\App\Models\RestaurantPromotion::WEEKDAYS as $day)
                        <label class="iu-display-flex iu-align-items-center iu-gap-2 iu-font-size-0-88rem">
                            <input type="checkbox" name="days_of_week[]" value="{{ $day }}"
                                @checked(in_array($day, old('days_of_week', []), true))>
                            {{ ucfirst($day) }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="iu-grid-column-1-1"><x-form-field name="description" label="Details (optional)" type="textarea" :rows="2" :value="old('description')" /></div>
            <div class="iu-grid-column-1-1"><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Add promotion</button></div>
        </form>
        <x-data-table caption="Promotions" :columns="['Promotion', 'Window', 'Status', 'Actions']">
            @forelse($promotions as $promo)
                <tr>
                    <td><strong>{{ $promo->title }}</strong>@if($promo->promo_label)<span class="eb-badge eb-badge-info">{{ $promo->promo_label }}</span>@endif
                        @if($promo->description)<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($promo->description, 90) }}</div>@endif</td>
                    <td class="eb-help-text">{{ $promo->starts_on?->format('M j, Y') ?? 'Any time' }} – {{ $promo->ends_on?->format('M j, Y') ?? 'ongoing' }}</td>
                    <td><span class="eb-badge {{ $promo->isCurrent() ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $promo->isCurrent() ? 'Live' : ($promo->is_active ? 'Scheduled' : 'Off') }}</span></td>
                    <td>
                        <div class="eb-cluster iu-gap-var-space-2">
                            <details>
                                <summary class="eb-btn eb-btn-ghost eb-btn-sm" style="display:inline-block;cursor:pointer;">Edit</summary>
                                <form method="POST" action="{{ route('host.restaurant.promotions.update', [$organizer->id, $promo->id]) }}" class="eb-stack iu-gap-var-space-2 iu-margin-top-var-space-2" style="min-width:280px;">
                                    @csrf
                                    <x-form-field name="title" label="Title" :value="$promo->title" maxlength="160" required />
                                    <x-form-field name="promo_label" label="Badge label" :value="$promo->promo_label" maxlength="80" />
                                    <x-form-field name="starts_on" label="Starts" type="date" :value="$promo->starts_on?->format('Y-m-d')" />
                                    <x-form-field name="ends_on" label="Ends" type="date" :value="$promo->ends_on?->format('Y-m-d')" />
                                    <fieldset>
                                        <legend class="eb-label">Runs on</legend>
                                        <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                                            @foreach(\App\Models\RestaurantPromotion::WEEKDAYS as $day)
                                                <label class="iu-display-flex iu-align-items-center iu-gap-2 iu-font-size-0-88rem">
                                                    <input type="checkbox" name="days_of_week[]" value="{{ $day }}"
                                                        @checked(in_array($day, (array) $promo->days_of_week, true))>
                                                    {{ ucfirst($day) }}
                                                </label>
                                            @endforeach
                                        </div>
                                    </fieldset>
                                    <x-form-field name="description" label="Details" type="textarea" :rows="2" :value="$promo->description" />
                                    <x-form-field type="checkbox" name="is_active" label="Active" :checked="$promo->is_active" />
                                    <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Save</button>
                                </form>
                            </details>
                            <form method="POST" action="{{ route('host.restaurant.promotions.destroy', [$organizer->id, $promo->id]) }}" onsubmit="return confirm('Remove this promotion?');">@csrf @method('DELETE')
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Remove</button></form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="4"><x-empty-state icon="tag" title="No promotions yet" description="Add a special or deal above." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Orders --}}
    <section class="eb-panel card" aria-labelledby="orders-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="orders-heading" class="eb-card-title card-title">Orders</h2>
            <p class="eb-card-subtitle card-subtitle">Orders placed through your public ordering page. Verify payment, then move each order through preparation.</p>
        </div></div>
        <x-data-table caption="Restaurant orders" :columns="['Order', 'Customer', 'Items', 'Fulfilment', 'Payment', 'Actions']">
            @forelse($orders as $order)
                @php($caps = $order->getAttribute('host_capabilities') ?? [])
                <tr>
                    <td>
                        <strong>{{ $order->order_number }}</strong>
                        <div class="eb-help-text">{{ $order->created_at?->format('M j, g:i A') }} · {{ \App\Support\Money::formatMinor((int) $order->total_minor, $order->currency) }}</div>
                        @if($order->food_fulfillment_method === 'preorder' && $order->preorder_for)
                            <div class="eb-help-text">Ready by {{ $order->preorder_for->format('M j, g:i A') }}</div>
                        @elseif($order->food_fulfillment_method === 'delivery' && $order->delivery_location)
                            <div class="eb-help-text">Deliver to: {{ $order->delivery_location }}</div>
                        @endif
                    </td>
                    <td>{{ $order->customer_name }}<div class="eb-help-text">{{ $order->customer_phone }}</div>
                        @if($order->is_guest_order)<div class="eb-help-text">Guest · {{ $order->guest_email }}</div>@endif</td>
                    <td class="eb-help-text">
                        @foreach($order->items as $line)
                            <div>{{ $line->quantity }}× {{ $line->name }}@if($line->selected_options_summary) ({{ implode(', ', (array) $line->selected_options_summary) }})@endif</div>
                        @endforeach
                    </td>
                    <td><span class="eb-badge eb-badge-info">{{ ucfirst(str_replace('_', ' ', (string) $order->fulfillment_status)) }}</span></td>
                    <td>
                        <span class="eb-badge {{ in_array($order->status, ['paid','partially_refunded'], true) ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ ucfirst(str_replace('_', ' ', $order->status)) }}</span>
                        @if($order->method)<div class="eb-help-text">{{ $order->method }}</div>@endif
                    </td>
                    <td>
                        <div class="eb-stack iu-gap-var-space-2">
                            @if($caps['verify'] ?? false)
                                <form method="POST" action="{{ route('host.restaurant.orders.payment', [$organizer->id, $order->id]) }}" class="eb-stack iu-gap-var-space-1">
                                    @csrf
                                    <select name="status" class="eb-input" style="max-width:150px;">
                                        @foreach($paymentStatuses as $status)
                                            <option value="{{ $status }}" @selected($order->status === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }}</option>
                                        @endforeach
                                    </select>
                                    <input type="text" name="rejection_reason" class="eb-input" placeholder="Rejection reason (if rejecting)" style="max-width:150px;">
                                    <button class="eb-btn eb-btn-secondary eb-btn-sm" type="submit">Update payment</button>
                                </form>
                            @endif
                            @if($caps['collect'] ?? false)
                                <form method="POST" action="{{ route('host.restaurant.orders.fulfillment', [$organizer->id, $order->id]) }}" class="eb-stack iu-gap-var-space-1">
                                    @csrf
                                    <select name="fulfillment_status" class="eb-input" style="max-width:150px;">
                                        @foreach($fulfillmentStatuses as $status)
                                            <option value="{{ $status }}" @selected(($order->fulfillment_status ?: 'unprepared') === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }}</option>
                                        @endforeach
                                    </select>
                                    <button class="eb-btn eb-btn-secondary eb-btn-sm" type="submit">Update status</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6"><x-empty-state icon="receipt" title="No orders yet" description="Orders placed through your ordering page will appear here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Reviews --}}
    <section class="eb-panel card" aria-labelledby="reviews-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="reviews-heading" class="eb-card-title card-title">Reviews</h2>
            <p class="eb-card-subtitle card-subtitle">Customer feedback on your public page. Hide anything inappropriate and respond publicly.</p>
        </div></div>
        <x-data-table caption="Restaurant reviews" :columns="['Review', 'Customer', 'Rating', 'Status', 'Actions']">
            @forelse($reviews as $review)
                <tr>
                    <td>
                        <strong>{{ str_repeat('★', (int) $review->rating) }}{{ str_repeat('☆', 5 - (int) $review->rating) }}</strong>
                        @if($review->title)<div>{{ $review->title }}</div>@endif
                        @if($review->body)<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($review->body, 140) }}</div>@endif
                        @if($review->host_response)<div class="eb-help-text" style="font-style:italic;">You replied: {{ \Illuminate\Support\Str::limit($review->host_response, 100) }}</div>@endif
                    </td>
                    <td>{{ $review->user?->name ?? $review->customer_name }}
                        @if($review->is_verified_purchase)<div><span class="eb-badge eb-badge-success">Verified order</span></div>@endif
                        <div class="eb-help-text">{{ $review->created_at?->format('M j, Y') }}</div></td>
                    <td>{{ $review->rating }}/5</td>
                    <td><span class="eb-badge {{ $review->is_visible ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $review->is_visible ? 'Visible' : 'Hidden' }}</span></td>
                    <td>
                        <div class="eb-stack iu-gap-var-space-2">
                            <form method="POST" action="{{ route('host.restaurant.reviews.toggle', [$organizer->id, $review->id]) }}">@csrf
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">{{ $review->is_visible ? 'Hide' : 'Show' }}</button></form>
                            <details>
                                <summary class="eb-btn eb-btn-ghost eb-btn-sm" style="display:inline-block;cursor:pointer;">Respond</summary>
                                <form method="POST" action="{{ route('host.restaurant.reviews.respond', [$organizer->id, $review->id]) }}" class="eb-stack iu-gap-var-space-2 iu-margin-top-var-space-2" style="min-width:240px;">
                                    @csrf
                                    <textarea name="host_response" class="eb-input" rows="3" maxlength="2000" placeholder="Your public reply…">{{ $review->host_response }}</textarea>
                                    <button class="eb-btn eb-btn-secondary eb-btn-sm" type="submit">Post response</button>
                                </form>
                            </details>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><x-empty-state icon="star" title="No reviews yet" description="Customer reviews of your restaurant will appear here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Food gallery --}}
    <section class="eb-panel card" aria-labelledby="photos-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="photos-heading" class="eb-card-title card-title">Food gallery</h2>
            <p class="eb-card-subtitle card-subtitle">Professional food and venue photographs for your public page.</p>
        </div></div>
        <form method="POST" action="{{ route('host.restaurant.photos.store', $organizer->id) }}" enctype="multipart/form-data" class="eb-grid-3 iu-gap-var-space-3 iu-margin-bottom-var-space-4">
            @csrf
            <x-form-field name="photo" label="Photo" type="file" accept=".jpg,.jpeg,.png,.webp" required />
            <x-form-field name="caption" label="Caption (optional)" :value="old('caption')" maxlength="190" />
            <x-form-field name="kind" label="Kind" type="select" :options="$photoKinds" :value="old('kind', 'gallery')" />
            <div class="iu-grid-column-1-1"><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Add photo</button></div>
        </form>
        @if($photos->isNotEmpty())
            <div class="eb-grid-3 iu-gap-var-space-3">
                @foreach($photos as $photo)
                    @php($img = $photo->responsiveImage())
                    <figure class="eb-panel iu-padding-var-space-2 iu-margin-0">
                        @if($img)<x-responsive-image :image="$img" sizes="(min-width: 768px) 33vw, 100vw" class="iu-width-100 iu-border-radius-10px" />@endif
                        <figcaption class="eb-help-text iu-margin-top-var-space-1">
                            {{ $photo->caption ?: $photoKinds[$photo->kind] ?? 'Photo' }}
                            <form method="POST" action="{{ route('host.restaurant.photos.destroy', [$organizer->id, $photo->id]) }}" class="iu-display-inline" onsubmit="return confirm('Remove this photo?');">@csrf @method('DELETE')
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Remove</button></form>
                        </figcaption>
                    </figure>
                @endforeach
            </div>
        @else
            <x-empty-state icon="image" title="No photos yet" description="Upload your first food photo above." />
        @endif
    </section>
</div>
@endsection
