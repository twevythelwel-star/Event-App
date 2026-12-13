{{--
    The restaurant storefront sections, rendered inside organizers/show when the organizer has a
    published restaurant profile. Expects $organizer, $restaurant (profile/menu/promotions/photos),
    $isVerified and $businessTypeLabel-ish data passed from the parent view.
--}}
@php
    $rp = $restaurant['profile'];
    $dayNames = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
    $orderingLabels = ['pickup' => 'Pickup', 'delivery' => 'Delivery', 'preorder' => 'Preorder'];
    $street = $rp->publicStreetAddress();
    $locality = $rp->publicLocality();
    $modes = $rp->orderingModes();
@endphp

@if($rp->story || $rp->cuisine_focus || $rp->year_established)
    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Our story</h2>
    <section class="eb-card eb-checkout-body iu-margin-bottom-var-space-5">
        <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap iu-margin-bottom-var-space-2">
            @if($rp->cuisine_focus)<span class="eb-badge eb-badge-info">{{ $rp->cuisine_focus }}</span>@endif
            @if($rp->year_established)<span class="eb-badge eb-badge-neutral">Est. {{ $rp->year_established }}</span>@endif
            @if($rp->food_permit_reference)<span class="eb-badge eb-badge-success" title="The business reports a food permit on file">Food permit on file</span>@endif
            @if($isVerified)<span class="eb-badge eb-badge-success">✓ Verified business</span>@endif
        </div>
        @if($rp->story)<p class="iu-margin-0 iu-white-space-pre-line">{{ $rp->story }}</p>@endif
    </section>
@endif

<div class="eb-grid-2" style="align-items:start;">
    @if($rp->hours)
        <section class="eb-card eb-checkout-body" aria-labelledby="hours-heading">
            <h2 id="hours-heading" class="eb-text-section-title iu-margin-0-0-var-space-2">Hours</h2>
            <dl class="eb-stack iu-gap-4px iu-margin-0" style="display:grid;grid-template-columns:auto 1fr;gap:4px 12px;">
                @foreach($dayNames as $day => $label)
                    @php($entry = $rp->hours[$day] ?? null)
                    @if($entry)
                        <dt class="eb-help-text">{{ $label }}</dt>
                        <dd class="iu-margin-0">
                            @if(!empty($entry['closed'])) Closed
                            @elseif(isset($entry['open'], $entry['close'])) {{ substr($entry['open'],0,5) }} – {{ substr($entry['close'],0,5) }} @endif
                        </dd>
                    @endif
                @endforeach
            </dl>
        </section>
    @endif

    @if($street || $locality !== '' || $modes !== [])
        <section class="eb-card eb-checkout-body" aria-labelledby="visit-heading">
            <h2 id="visit-heading" class="eb-text-section-title iu-margin-0-0-var-space-2">Visit &amp; order</h2>
            @if($street || $locality !== '')
                <p class="iu-margin-0-0-var-space-2"><x-icon name="map-pin" size="sm" />
                    {{ $street ? $street.($locality !== '' ? ', '.$locality : '') : $locality }}
                    @if(! $street && $rp->isHomeBased())<span class="eb-help-text">(home-based — street address private)</span>@endif
                </p>
            @endif
            @if($modes !== [])
                <p class="iu-margin-0-0-var-space-1"><strong>Ordering:</strong>
                    {{ collect($modes)->map(fn ($m) => $orderingLabels[$m] ?? ucfirst($m))->implode(' · ') }}</p>
                @if($rp->offersOrdering('pickup') && $rp->pickup_instructions)
                    <p class="eb-help-text iu-margin-0-0-var-space-1"><strong>Pickup:</strong> {{ $rp->pickup_instructions }}</p>
                @endif
                @if($rp->offersOrdering('delivery') && $rp->delivery_notes)
                    <p class="eb-help-text iu-margin-0-0-var-space-1"><strong>Delivery:</strong> {{ $rp->delivery_notes }}</p>
                @endif
                @if($rp->offersOrdering('preorder') && $rp->preorder_note)
                    <p class="eb-help-text iu-margin-0"><strong>Preorder:</strong> {{ $rp->preorder_note }}</p>
                @endif
                <p class="iu-margin-var-space-3-0-0">
                    <a class="eb-btn eb-btn-primary eb-btn-sm" href="{{ route('organizers.order.create', $organizer->slug) }}">Order now</a>
                </p>
            @endif
        </section>
    @endif
</div>

@if($restaurant['menu']->isNotEmpty())
    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Menu</h2>
    <div class="eb-grid-2" style="align-items:start;">
        @foreach($restaurant['menu'] as $category => $items)
            <section class="eb-card eb-checkout-body" aria-labelledby="menu-{{ \Illuminate\Support\Str::slug($category) }}">
                <h3 id="menu-{{ \Illuminate\Support\Str::slug($category) }}" class="eb-card-title card-title iu-margin-0-0-var-space-2">{{ $category }}</h3>
                <ul class="eb-stack iu-gap-var-space-3 iu-list-style-none iu-margin-0 iu-padding-0">
                    @foreach($items as $item)
                        @php($img = $item->responsiveImage())
                        <li>
                            <div class="iu-display-flex iu-gap-var-space-3">
                                @if($img)
                                    <x-responsive-image :image="$img" sizes="96px" class="iu-width-96px iu-height-96px iu-border-radius-10px iu-flex-shrink-0" />
                                @endif
                                <div class="iu-flex-1">
                                    <div class="iu-display-flex iu-justify-content-space-between iu-gap-var-space-2">
                                        <strong>{{ $item->name }}</strong>
                                        <span class="iu-font-weight-700">{{ $item->formattedPrice() }}</span>
                                    </div>
                                    @if($item->description)<p class="eb-text-supporting iu-margin-2px-0-0 iu-font-size-0-88rem">{{ $item->description }}</p>@endif
                                    <p class="eb-help-text iu-margin-2px-0-0">
                                        @if($item->portion_size){{ $item->portion_size }} · @endif
                                        {{ collect((array) $item->dietary_tags)->map(fn ($t) => str_replace('_', ' ', ucfirst($t)))->implode(' · ') }}
                                    </p>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
@endif

@if($restaurant['promotions']->isNotEmpty())
    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Promotions</h2>
    <div class="eb-grid-2" style="align-items:start;">
        @foreach($restaurant['promotions'] as $promo)
            <article class="eb-card eb-checkout-body">
                <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                    @if($promo->promo_label)<span class="eb-badge eb-badge-success">{{ $promo->promo_label }}</span>@endif
                    <strong>{{ $promo->title }}</strong>
                </div>
                @if($promo->description)<p class="eb-text-supporting iu-margin-var-space-2-0-0">{{ $promo->description }}</p>@endif
                <p class="eb-help-text iu-margin-var-space-1-0-0">
                    @if($promo->starts_on || $promo->ends_on)
                        {{ $promo->starts_on?->format('M j, Y') ?? 'Now' }} – {{ $promo->ends_on?->format('M j, Y') ?? 'ongoing' }}
                    @else
                        Always on
                    @endif
                    @if($promo->daysLabel()) · {{ $promo->daysLabel() }}@endif
                </p>
            </article>
        @endforeach
    </div>
@endif

@if(($restaurant['reviews'] ?? collect())->isNotEmpty() || ($restaurant['canReview'] ?? false))
    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Reviews</h2>
    @php($stats = $restaurant['reviewStats'] ?? null)
    @if($stats && $stats->review_count > 0)
        <p class="eb-text-supporting iu-margin-0-0-var-space-3">
            <strong style="font-size:1.2rem;">{{ number_format((float) $stats->average_rating, 1) }}★</strong>
            · {{ $stats->review_count }} {{ \Illuminate\Support\Str::plural('review', $stats->review_count) }}
        </p>
    @endif

    <div class="eb-grid-2" style="align-items:start;">
        <div>
            @forelse($restaurant['reviews'] ?? [] as $review)
                <article class="eb-card eb-checkout-body iu-margin-bottom-var-space-3">
                    <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                        <strong>{{ str_repeat('★', (int) $review->rating) }}{{ str_repeat('☆', 5 - (int) $review->rating) }}</strong>
                        @if($review->is_verified_purchase)<span class="eb-badge eb-badge-success">Verified order</span>@endif
                    </div>
                    @if($review->title)<h3 class="eb-card-title card-title iu-margin-var-space-1-0-0" style="font-size:1rem;">{{ $review->title }}</h3>@endif
                    @if($review->body)<p class="eb-text-supporting iu-margin-var-space-1-0-0" style="white-space:pre-line;">{{ $review->body }}</p>@endif
                    <p class="eb-help-text iu-margin-var-space-2-0-0">{{ $review->user?->name ?? $review->customer_name }} · {{ $review->created_at?->format('M j, Y') }}</p>
                    @if($review->host_response)
                        <div class="eb-panel iu-padding-var-space-3 iu-margin-top-var-space-2" style="background:var(--color-surface-alt, #f8fafc);">
                            <p class="eb-text-label iu-margin-0-0-2px">Response from {{ $organizer->name }}</p>
                            <p class="eb-text-supporting iu-margin-0" style="white-space:pre-line;">{{ $review->host_response }}</p>
                        </div>
                    @endif
                </article>
            @empty
                <p class="eb-text-supporting">No reviews yet — be the first to share your experience.</p>
            @endforelse
        </div>

        @if($restaurant['canReview'])
            <section class="eb-card eb-checkout-body" aria-labelledby="review-form-heading">
                <h3 id="review-form-heading" class="eb-card-title card-title iu-margin-0-0-var-space-2">
                    {{ ($restaurant['myReview'] ?? null) ? 'Update your review' : 'Write a review' }}</h3>
                <form method="POST" action="{{ route('organizers.review.store', $organizer->slug) }}" class="eb-stack" style="display:grid;gap:10px;">
                    @csrf
                    @if($restaurant['verifiedPurchase'])
                        <p class="eb-help-text iu-margin-0">✓ You have a paid order here — your review will be marked as a verified purchase.</p>
                    @endif
                    <div>
                        <label class="eb-text-label" for="review-rating">Rating</label>
                        <select id="review-rating" name="rating" class="eb-input" required>
                            @for($i = 5; $i >= 1; $i--)
                                <option value="{{ $i }}" @selected((int) old('rating', $restaurant['myReview']?->rating ?? 5) === $i)>{{ $i }} ★</option>
                            @endfor
                        </select>
                    </div>
                    <div>
                        <label class="eb-text-label" for="review-title">Title <span class="eb-help-text">(optional)</span></label>
                        <input type="text" id="review-title" name="title" class="eb-input" maxlength="160" value="{{ old('title', $restaurant['myReview']?->title) }}">
                    </div>
                    <div>
                        <label class="eb-text-label" for="review-body">Your review</label>
                        <textarea id="review-body" name="body" class="eb-input" rows="4" maxlength="5000">{{ old('body', $restaurant['myReview']?->body) }}</textarea>
                    </div>
                    <button type="submit" class="eb-btn eb-btn-primary">{{ ($restaurant['myReview'] ?? null) ? 'Update review' : 'Post review' }}</button>
                </form>
            </section>
        @else
            <p class="eb-help-text">Sign in to write a review.</p>
        @endif
    </div>
@endif

@if($restaurant['photos']->isNotEmpty())
    <h2 class="eb-text-section-title iu-margin-var-space-6-0-var-space-3">Food gallery</h2>
    <div class="eb-grid-3 iu-gap-var-space-3 iu-margin-bottom-var-space-5">
        @foreach($restaurant['photos'] as $photo)
            @php($img = $photo->responsiveImage())
            @if($img)
                <figure class="eb-panel iu-padding-0 iu-margin-0 iu-overflow-hidden">
                    <x-responsive-image :image="$img" sizes="(min-width: 768px) 33vw, 100vw" class="iu-width-100" />
                    @if($photo->caption)<figcaption class="eb-help-text iu-padding-var-space-2">{{ $photo->caption }}</figcaption>@endif
                </figure>
            @endif
        @endforeach
    </div>
@endif
