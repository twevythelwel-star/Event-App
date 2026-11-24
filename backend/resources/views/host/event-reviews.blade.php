@extends('layouts.app')

@section('title', 'Reviews — ' . $eventModel->title . ' — EventBite')
@section('page-title', 'Event reviews')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Reviews" :badge="$eventModel->title"
                   description="Customer reviews for this event. Hidden reviews stay on record but are not shown publicly." />

    <div class="eb-grid-3">
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div style="font-size:2rem;font-weight:800;">{{ $stats['average'] ? number_format($stats['average'], 1) : '—' }}</div>
            <div class="eb-help-text eb-m-0">Average rating · {{ $stats['count'] }} visible</div>
        </div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div style="font-size:2rem;font-weight:800;">{{ $stats['hidden'] }}</div>
            <div class="eb-help-text eb-m-0">Hidden by you</div>
        </div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;">
            <div style="font-size:2rem;font-weight:800;">{{ $reviews->total() }}</div>
            <div class="eb-help-text eb-m-0">Total reviews received</div>
        </div>
    </div>

    @if($reviews->isEmpty())
        <x-empty-state title="No reviews yet" description="Reviews appear here after customers who bought tickets or ordered food share their experience." />
    @else
        <div class="eb-stack" style="gap: var(--space-3);">
            @foreach($reviews as $review)
                <article class="eb-panel card" style="padding: var(--space-4); {{ $review->is_visible ? '' : 'opacity:.65;' }}">
                    <div class="eb-cluster" style="justify-content: space-between; flex-wrap: wrap;">
                        <div>
                            <strong>{{ $review->user?->name ?? 'Customer' }}</strong>
                            <span aria-label="{{ $review->rating }} out of 5 stars" style="color: var(--color-warning-text, #f59e0b); margin-left: var(--space-2);">{{ str_repeat('★', $review->rating) }}<span style="color: var(--color-text-muted);">{{ str_repeat('★', 5 - $review->rating) }}</span></span>
                            @unless($review->is_visible)<span class="eb-badge eb-badge-secondary" style="margin-left:var(--space-2);">Hidden</span>@endunless
                        </div>
                        <span class="eb-help-text eb-m-0">{{ $review->created_at?->diffForHumans() }}</span>
                    </div>
                    @if($review->title)<h3 style="margin: var(--space-2) 0 0; font-size: 0.95rem;">{{ $review->title }}</h3>@endif
                    @if($review->body)<p style="margin: var(--space-2) 0 0; color: var(--color-text-secondary); font-size: 0.9rem;">{{ $review->body }}</p>@endif
                    <form class="eb-mt-3" action="{{ route('host.events.reviews.toggle', [$eventModel->id, $review->id]) }}" method="POST">
                        @csrf
                        <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">{{ $review->is_visible ? 'Hide from public' : 'Restore to public' }}</button>
                    </form>
                </article>
            @endforeach
        </div>
        <div>{{ $reviews->links() }}</div>
    @endif
</div>
@endsection
