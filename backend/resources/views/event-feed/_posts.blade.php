{{-- Live Event Feed posts for an event. Include with ['event' => $eventOrId]. --}}
@php
    $feedEvent = $event ?? null;
    $feedEventId = is_object($feedEvent) ? ($feedEvent->id ?? null) : $feedEvent;
    $feedPosts = $feedEventId ? \App\Models\EventFeedPost::forEvent((string) $feedEventId, 10) : collect();
@endphp
@if($feedPosts->isNotEmpty())
    <section class="eb-panel card iu-margin-bottom-var-space-4" aria-labelledby="live-feed-heading">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="live-feed-heading" class="eb-card-title card-title">Event updates</h2>
                <p class="eb-card-subtitle card-subtitle">Latest news from the organizer — schedule changes, offers, parking and more.</p>
            </div>
        </div>
        <ol class="eb-stack iu-gap-var-space-3 iu-list-style-none iu-margin-0 iu-padding-0">
            @foreach($feedPosts as $post)
                <li class="iu-padding-left-var-space-3" style="border-left: 3px solid {{ $post->kind === 'emergency' ? 'var(--color-danger, #dc2626)' : 'var(--color-accent)' }}">
                    <div class="eb-cluster iu-gap-var-space-2">
                        <span class="eb-badge {{ $post->kind === 'emergency' ? 'eb-badge-danger' : ($post->is_pinned ? 'eb-badge-warning' : 'eb-badge-info') }}">{{ $post->kindLabel() }}</span>
                        @if($post->is_pinned)<span class="eb-badge eb-badge-neutral">Pinned</span>@endif
                        <strong>{{ $post->title }}</strong>
                        <span class="eb-help-text">{{ $post->created_at->diffForHumans() }}</span>
                    </div>
                    <p class="iu-margin-var-space-2-0-0">{{ $post->body }}</p>
                </li>
            @endforeach
        </ol>
    </section>
@endif
