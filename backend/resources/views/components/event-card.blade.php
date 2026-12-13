{{--
    Event card for listings. The whole card is one link to the event page.
    Shows: flyer, name, city and state, date and local time, category, starting ticket price, availability,
    and the host. Price and availability come from App\Support\EventListing, so the card never claims more
    than the event's data supports. A directory listing (decision 0015) instead shows that it is listed from public
    information, how sure the date is, its real organizer and only a price the organizer published.
    Props: event (App\Models\Event, with menuItems loaded), href (defaults to the event page),
           headingLevel (2–4, matches the page outline).
--}}
@props([
    'event',
    'href' => null,
    'headingLevel' => 3,
    'price' => null,
    // Pass the viewer's saved state when the page already knows it (avoids a query per card).
    'saved' => null,
    'showSave' => true,
    // Precomputed sold/held ticket counts for this event (ListingStock::forEvents) so a listing
    // of many cards doesn't run availability queries per card.
    'stock' => null,
])

@php
    $link = $href ?? route('events.show', $event->id);
    $tag = 'h' . max(2, min(4, (int) $headingLevel));
    $availability = \App\Support\EventListing::availability($event, $stock);
    $priceText = $price ?? \App\Support\EventListing::fromPriceText($event, $stock);
    $location = \App\Support\EventListing::location($event);
    $venueLine = implode(' · ', array_filter([$event->venue_name, $location]));
    $badge = ['success' => 'eb-badge-success', 'danger' => 'eb-badge-error', 'warning' => 'eb-badge-warning'][$availability['tone']] ?? 'eb-badge-info';
    $traditions = array_slice($event->traditionLabels(), 0, 2);
    $hasMenu = $event->supports_food_ordering && $event->relationLoaded('menuItems') && $event->menuItems->where('is_active', true)->isNotEmpty();
    $canSave = $showSave && auth()->check();
    $isDirectory = \App\Support\DirectoryListing::is($event);
    $verification = \App\Support\DirectoryListing::verification($event);
    if ($isDirectory) {
        $directoryPrice = \App\Support\DirectoryListing::price($event);
        $priceText = $directoryPrice['text'] ?? 'Tickets on the organizer’s site';
        $badge = $verification?->hasConfirmedDate() ? 'eb-badge-success' : 'eb-badge-warning';
        $availability = ['label' => $verification?->label() ?? 'Listed event', 'tone' => 'info'];
    }
    $availabilityLabel = \App\Support\EventListing::hasEnded($event)
        ? 'PAST EVENT'
        : ($isDirectory ? $availability['label'] : (match ($availability['key']) {
            'closed' => 'CLOSED',
            default => $availability['label'],
        }));
    $isSaved = $canSave ? ($saved ?? \App\Models\SavedEvent::where('user_id', auth()->id())->where('event_id', $event->id)->exists()) : false;
@endphp

<article {{ $attributes->merge(['class' => 'eb-event-card']) }}>
    <a href="{{ $link }}" class="eb-card-link iu-display-flex iu-flex-direction-column iu-height-100" aria-label="{{ $event->title }}: view event details">
        <div class="eb-event-card-media">
            @php $cardCover = $event->coverImage(); @endphp
            <x-responsive-image :image="$cardCover" alt="" sizes="(min-width: 1280px) 400px, (min-width: 768px) 45vw, 100vw" />
            <div class="eb-event-card-scrim"></div>
            <x-image-label :image="$cardCover" />
            @if($event->category)
                <span class="eb-card-chip eb-badge eb-badge-info">{{ $event->category }}</span>
            @endif
            <span class="eb-card-chip eb-card-chip-end eb-badge {{ $badge }}">
                <span class="eb-badge-dot" aria-hidden="true"></span>
                <span>{{ $availabilityLabel }}</span>
            </span>
        </div>
        <div class="eb-event-card-body">
            @if($traditions !== [] || $hasMenu)
                <div class="eb-event-card-tags">
                    @foreach($traditions as $tradition)
                        <span class="eb-event-card-tag">{{ $tradition }}</span>
                    @endforeach
                    @if($hasMenu)
                        <span class="eb-event-card-tag eb-event-card-tag-food">Food menu</span>
                    @endif
                </div>
            @endif
            @if($isDirectory)
                <span class="eb-event-card-tag" data-directory-label>{{ \App\Support\DirectoryListing::LABEL }}</span>
            @endif
            <{{ $tag }} class="eb-text-card-title eb-clamp-2" style="margin: 0;">{{ $event->title }}</{{ $tag }}>
            <div class="eb-card-meta">
                <span class="eb-card-meta-row"><x-icon name="calendar" size="sm" /><span>@if($isDirectory){{ \App\Support\DirectoryListing::dateText($event) }}@else{{ $event->date_str }}@endif
                    @if($event->time_str && ! \App\Support\DirectoryListing::isUndated($event)) · {{ $event->time_str }}@endif
                </span></span>
                @if($venueLine !== '')
                    <span class="eb-card-meta-row"><x-icon name="map-pin" size="sm" /><span class="eb-clamp-2">{{ $venueLine }}</span></span>
                @endif
                @if($isDirectory && $event->source_organizer_name)
                    <span class="eb-card-meta-row eb-text-supporting"><span class="eb-clamp-2">Organized by {{ $event->source_organizer_name }}</span></span>
                @elseif($event->organizer_name)
                    <span class="eb-card-meta-row eb-text-supporting"><span class="eb-clamp-2">Hosted by {{ $event->organizer_name }}</span></span>
                @endif
            </div>
            <div class="eb-event-card-footer">
                <div class="eb-event-card-price-block">
                    <span class="eb-text-price">{{ $priceText ?? 'Tickets not on sale' }}</span>
                </div>
                <span class="eb-event-card-cta" aria-hidden="true">Details <span class="eb-event-card-cta-arrow">→</span></span>
            </div>
        </div>
    </a>
    @if($canSave)
        {{-- Save toggle sits beside the card link (never inside it) so the whole card stays one link. --}}
        <form method="POST" action="{{ route('events.save.toggle', $event->id) }}" class="eb-event-card-save">
            @csrf
            <button type="submit" class="eb-save-toggle{{ $isSaved ? ' is-saved' : '' }}"
                    aria-pressed="{{ $isSaved ? 'true' : 'false' }}"
                    aria-label="{{ $isSaved ? 'Remove ' . $event->title . ' from saved events' : 'Save ' . $event->title }}">
                <x-icon name="heart" size="sm" />
            </button>
        </form>
    @endif
</article>
