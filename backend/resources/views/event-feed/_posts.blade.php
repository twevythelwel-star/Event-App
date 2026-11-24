{{-- Live Event Feed posts for an event. Include with ['event' => $eventOrId]. --}}
@php
    $feedEvent = $event ?? null;
    $feedEventId = is_object($feedEvent) ? ($feedEvent->id ?? null) : $feedEvent;
    $feedPosts = $feedEventId ? \App\Models\EventFeedPost::forEvent((string) $feedEventId, 10) : collect();
@endphp
@if($feedPosts->isNotEmpty())
    <section class="eb-panel card" aria-labelledby="live-feed-heading" style="margin-bottom: var(--space-4);">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="live-feed-heading" class="eb-card-title card-title">Event updates</h2>
                <p class="eb-card-subtitle card-subtitle">Latest news from the organizer — schedule changes, offers, parking and more.</p>
            </div>
        </div>
        <ol class="eb-stack" style="gap: var(--space-3); list-style: none; margin: 0; padding: 0;">
            @foreach($feedPosts as $post)
                <li style="border-left: 3px solid {{ $post->kind === 'emergency' ? 'var(--color-danger, #dc2626)' : 'var(--color-accent)' }}; padding-left: var(--space-3);">
                    <div class="eb-cluster" style="gap: var(--space-2);">
                        <span class="eb-badge {{ $post->kind === 'emergency' ? 'eb-badge-danger' : ($post->is_pinned ? 'eb-badge-warning' : 'eb-badge-info') }}">{{ $post->kindLabel() }}</span>
                        @if($post->is_pinned)<span class="eb-badge eb-badge-neutral">Pinned</span>@endif
                        <strong>{{ $post->title }}</strong>
                        <span class="eb-help-text">{{ $post->created_at->diffForHumans() }}</span>
                    </div>
                    <p style="margin: var(--space-2) 0 0;">{{ $post->body }}</p>
                </li>
            @endforeach
        </ol>
    </section>
@endif
