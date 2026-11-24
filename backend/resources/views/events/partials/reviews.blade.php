    <section id="reviews" aria-labelledby="reviews-heading" style="margin-top: var(--layout-section-gap, 48px);">
        <div class="eb-home-section-head">
            <h2 id="reviews-heading" class="eb-text-section-title eb-m-0">Reviews</h2>
            @if(($ratingSummary['count'] ?? 0) > 0)
                <span class="eb-badge eb-badge-warning">★ {{ number_format($ratingSummary['average'], 1) }} · {{ $ratingSummary['count'] }}</span>
            @endif
        </div>

        @if(($visibleReviews ?? collect())->isNotEmpty())
            <div class="eb-grid-3 eb-mt-4">
                @foreach($visibleReviews as $review)
                    <article class="eb-panel card" style="padding: var(--space-4);">
                        <div class="eb-cluster" style="justify-content: space-between;">
                            <strong>{{ $review->user?->name ?? 'Guest' }}</strong>
                            <span aria-label="{{ $review->rating }} out of 5 stars" style="color: var(--color-warning-text, #f59e0b); font-weight: 700;">{{ str_repeat('★', $review->rating) }}<span style="color: var(--color-text-muted);">{{ str_repeat('★', 5 - $review->rating) }}</span></span>
                        </div>
                        @if($review->title)<h3 style="margin: var(--space-2) 0 0; font-size: 0.95rem;">{{ $review->title }}</h3>@endif
                        @if($review->body)<p style="margin: var(--space-2) 0 0; color: var(--color-text-secondary); font-size: 0.9rem; line-height: 1.5;">{{ $review->body }}</p>@endif
                        <p class="eb-help-text" style="margin-top: var(--space-2); margin-bottom: 0;">{{ $review->created_at?->diffForHumans() }}</p>
                    </article>
                @endforeach
            </div>
        @elseif(($ratingSummary['count'] ?? 0) === 0)
            <p class="eb-help-text eb-mt-3">No reviews yet. Reviews come from customers who bought tickets or ordered food for this event.</p>
        @endif

        @auth
            @if($reviewData['can_review'] ?? false)
                <div class="eb-panel card" style="margin-top: var(--space-4); padding: var(--space-4);">
                    <h3 style="margin: 0 0 var(--space-3); font-size: 1rem;">{{ $reviewData['existing'] ? 'Update your review' : 'Write a review' }}</h3>
                    <form action="{{ route('events.review.store', $event->id) }}" method="POST" class="eb-stack" style="gap: var(--space-3);">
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
                        <div class="eb-cluster" style="gap: var(--space-3);">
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
                <p class="eb-help-text eb-mt-3">Bought tickets or ordered food? <a href="{{ route('login') }}" style="color: var(--color-accent);">Sign in</a> to leave a review.</p>
            @endif
        @else
            <p class="eb-help-text eb-mt-3">Bought tickets or ordered food? <a href="{{ route('login') }}" style="color: var(--color-accent);">Sign in</a> to leave a review.</p>
        @endauth
    </section>
