    <section class="iu-margin-top-var-layout-section-gap-48px" id="reviews" aria-labelledby="reviews-heading">
        <div class="eb-home-section-head">
            <h2 id="reviews-heading" class="eb-text-section-title eb-m-0">Reviews</h2>
            @if(($ratingSummary['count'] ?? 0) > 0)
                <span class="eb-badge eb-badge-warning">★ {{ number_format($ratingSummary['average'], 1) }} · {{ $ratingSummary['count'] }}</span>
            @endif
        </div>

        @if(($visibleReviews ?? collect())->isNotEmpty())
            <div class="eb-grid-3 eb-mt-4">
                @foreach($visibleReviews as $review)
                    <article class="eb-panel card iu-padding-var-space-4">
                        <div class="eb-cluster iu-justify-content-space-between">
                            <strong>{{ $review->user?->name ?? 'Guest' }}</strong>
                            <span class="iu-color-var-color-warning-text-f59e0b iu-font-weight-700" aria-label="{{ $review->rating }} out of 5 stars">{{ str_repeat('★', $review->rating) }}<span class="iu-color-var-color-text-muted">{{ str_repeat('★', 5 - $review->rating) }}</span></span>
                        </div>
                        @if($review->title)<h3 class="iu-margin-var-space-2-0-0 iu-font-size-0-95rem">{{ $review->title }}</h3>@endif
                        @if($review->body)<p class="iu-margin-var-space-2-0-0 iu-color-var-color-text-secondary iu-font-size-0-9rem iu-line-height-1-5">{{ $review->body }}</p>@endif
                        <p class="eb-help-text iu-margin-top-var-space-2 iu-margin-bottom-0">{{ $review->created_at?->diffForHumans() }}</p>
                    </article>
                @endforeach
            </div>
        @elseif(($ratingSummary['count'] ?? 0) === 0)
            <p class="eb-help-text eb-mt-3">No reviews yet. Reviews come from customers who bought tickets or ordered food for this event.</p>
        @endif

        @auth
            @if($reviewData['can_review'] ?? false)
                <div class="eb-panel card iu-margin-top-var-space-4 iu-padding-var-space-4">
                    <h3 class="iu-margin-0-0-var-space-3 iu-font-size-1rem">{{ $reviewData['existing'] ? 'Update your review' : 'Write a review' }}</h3>
                    <form action="{{ route('events.review.store', $event->id) }}" method="POST" class="eb-stack iu-gap-var-space-3">
                        @csrf
                        <label class="eb-form-field">Rating
                            <select name="rating" class="eb-input" required>
                                @foreach([5 => '★★★★★ — Loved it', 4 => '★★★★ — Great', 3 => '★★★ — It was okay', 2 => '★★ — Disappointing', 1 => '★ — Poor'] as $value => $label)
                                    <option value="{{ $value }}" @selected((int) old('rating', $reviewData['existing']?->rating ?? 5) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <x-form-field name="title" label="Title (optional)" :value="old('title', $reviewData['existing']?->title)" placeholder="Sum it up in a few words" />
                        <x-form-field name="body" type="textarea" label="Your review (optional)" :rows="4" :value="old('body', $reviewData['existing']?->body)" placeholder="What was the food, music, vibe and organization like?" />
                        <div class="eb-cluster iu-gap-var-space-3">
                            <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">{{ $reviewData['existing'] ? 'Update review' : 'Post review' }}</button>
                            @if($reviewData['existing'])
                                <button type="submit" form="review-delete-form" class="eb-btn eb-btn-secondary">Remove my review</button>
                            @endif
                        </div>
                    </form>
                    @if($reviewData['existing'])
                        <form id="review-delete-form" action="{{ route('events.review.destroy', $event->id) }}" method="POST">
                            @csrf @method('DELETE')
                        </form>
                    @endif
                </div>
            @elseif(!($reviewData['existing'] ?? null))
                <p class="eb-help-text eb-mt-3">Bought tickets or ordered food? <a class="iu-color-var-color-accent" href="{{ route('login') }}">Sign in</a> to leave a review.</p>
            @endif
        @else
            <p class="eb-help-text eb-mt-3">Bought tickets or ordered food? <a class="iu-color-var-color-accent" href="{{ route('login') }}">Sign in</a> to leave a review.</p>
        @endauth
    </section>
