@extends('layouts.app')

@section('title', 'Communication — ' . $event->title . ' — EventBite')
@section('page-title', 'Communication center')

@section('content')
<div class="eb-stack iu-gap-var-layout-section-gap">
    <x-page-header title="Communication center" :badge="$event->title"
                   description="Publish to the Live Event Feed and message attendees by email and SMS. Emergency notices belong in the Emergency Command Center.">
        <x-button variant="secondary" size="sm" :href="route('host.events.emergency', $event->id)">Emergency center</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

    <x-alert type="info" title="Delivery">Announcements queue email + SMS through the same idempotent pipeline as order notifications — each order/contact pair is messaged at most once per post, and failed sends can be retried.</x-alert>

    <div class="eb-grid-2">
        {{-- Compose --}}
        <section class="eb-panel card" aria-labelledby="compose-heading">
            <div class="eb-card-header card-header"><div><h2 id="compose-heading" class="eb-card-title card-title">New announcement</h2>
            <p class="eb-card-subtitle card-subtitle">Posts to the feed and can notify {{ $recipientCount }} order{{ $recipientCount === 1 ? '' : 's' }} by email/SMS.</p></div></div>
            <form method="POST" action="{{ route('host.events.communication.announce', $event->id) }}" class="eb-stack iu-gap-var-space-3">
                @csrf
                <x-form-field name="kind" label="Type" type="select" :options="\App\Models\EventFeedPost::KINDS" value="general" required />
                <x-form-field name="title" label="Headline" :value="old('title')" placeholder="e.g. Gates open at 4 PM — new entry plan" required />
                <x-form-field name="body" label="Message" type="textarea" :value="old('body')" required />
                <label class="eb-choice-label"><input type="checkbox" name="pin" value="1" {{ old('pin') ? 'checked' : '' }}> Pin to top of feed</label>
                <div class="eb-cluster iu-gap-var-space-2">
                    <button class="eb-btn eb-btn-primary" type="submit" data-confirm="Send this announcement to attendees by email and SMS, and publish it to the event feed?">Publish &amp; notify</button>
                </div>
            </form>
        </section>

        {{-- Feed-only post --}}
        <section class="eb-panel card" aria-labelledby="feedpost-heading">
            <div class="eb-card-header card-header"><div><h2 id="feedpost-heading" class="eb-card-title card-title">Feed-only post</h2>
            <p class="eb-card-subtitle card-subtitle">Publish to the Live Event Feed without messaging anyone — for routine updates.</p></div></div>
            <form method="POST" action="{{ route('host.events.communication.publish', $event->id) }}" class="eb-stack iu-gap-var-space-3">
                @csrf
                <x-form-field name="kind" label="Type" type="select" :options="\App\Models\EventFeedPost::KINDS" value="general" required />
                <x-form-field name="title" label="Headline" :value="old('title')" placeholder="e.g. Food truck moved to north lot" required />
                <x-form-field name="body" label="Message" type="textarea" :value="old('body')" required />
                <label class="eb-choice-label"><input type="checkbox" name="is_pinned" value="1" {{ old('is_pinned') ? 'checked' : '' }}> Pin to top</label>
                <label class="eb-choice-label"><input type="checkbox" name="notify" value="1"> Also notify attendees (email/SMS)</label>
                <button class="eb-btn eb-btn-secondary" type="submit">Publish to feed</button>
            </form>
        </section>
    </div>

    {{-- Host appreciation: personalized thank-you messages --}}
    <section class="eb-panel card" aria-labelledby="appreciation-heading">
        <div class="eb-card-header card-header"><div><h2 id="appreciation-heading" class="eb-card-title card-title">Thank-you messages</h2>
        <p class="eb-card-subtitle card-subtitle">Send a personal thank-you by email, SMS and lock-screen alert through the notification pipeline. Type <code>{name}</code> in the message to insert the attendee's first name. Guests and customers who opted out of news and promotions are never messaged.</p></div></div>
        <form method="POST" action="{{ route('host.events.communication.appreciation', $event->id) }}" class="eb-stack iu-gap-var-space-3">
            @csrf
            <x-form-field name="body" label="Message" type="textarea" :value="old('body')" required
                placeholder="Thank you for coming to {name} — we loved hosting you!" />
            <div class="eb-grid-2">
                <x-form-field name="audience" label="Recipients" type="select" :options="[
                    'all' => 'All eligible attendees',
                    'ticket_buyers' => 'Ticket purchasers only',
                    'food_buyers' => 'Food purchasers only',
                    'selected' => 'Selected recipients (pick below)',
                    'none' => 'No private messages',
                ]" :value="old('audience', 'all')" required />
                <div class="eb-stack iu-gap-var-space-2">
                    <label class="eb-choice-label"><input type="checkbox" name="post_public" value="1" {{ old('post_public') ? 'checked' : '' }}> Also post publicly on the event page</label>
                    <span class="eb-help-text">A public thank-you appears on the Live Event Feed for everyone to see.</span>
                </div>
            </div>
            @if(($appreciationRecipients ?? collect())->isNotEmpty())
                <details class="iu-margin-top-var-space-1">
                    <summary class="eb-help-text iu-cursor-pointer iu-font-weight-600">Pick individual recipients ({{ $appreciationRecipients->count() }} eligible order{{ $appreciationRecipients->count() === 1 ? '' : 's' }})</summary>
                    <div class="eb-stack iu-gap-var-space-2 iu-margin-top-var-space-2" style="max-height: 240px; overflow-y: auto;">
                        @foreach($appreciationRecipients as $recipient)
                            <label class="eb-choice-label">
                                <input type="checkbox" name="order_ids[]" value="{{ $recipient->id }}" {{ in_array($recipient->id, old('order_ids', []), true) ? 'checked' : '' }}>
                                {{ $recipient->customer_name ?: 'Guest' }} — {{ $recipient->order_number }}
                                @if($recipient->has_ticket)<span class="eb-badge eb-badge-info">Ticket</span>@endif
                                @if($recipient->has_food)<span class="eb-badge eb-badge-warning">Food</span>@endif
                            </label>
                        @endforeach
                    </div>
                </details>
            @else
                <p class="eb-help-text">No eligible attendee orders yet — thank-yous can be sent once orders exist.</p>
            @endif
            <div class="eb-cluster iu-gap-var-space-2">
                <button class="eb-btn eb-btn-primary" type="submit" data-confirm="Send this thank-you to the selected attendees by email, SMS and push?">Send thank-you</button>
            </div>
        </form>
    </section>

    {{-- Feed --}}
    <section class="eb-panel card" aria-labelledby="feed-heading">
        <div class="eb-card-header card-header"><div><h2 id="feed-heading" class="eb-card-title card-title">Live Event Feed</h2>
        <p class="eb-card-subtitle card-subtitle">Visible on the public event page, ticket pages and the staff terminal.</p></div></div>
        @forelse($posts as $post)
            <div class="iu-border-top-1px-solid-var-color-border iu-padding-var-space-3-0">
                <div class="eb-cluster iu-gap-var-space-2">
                    <span class="eb-badge {{ $post->kind === 'emergency' ? 'eb-badge-danger' : 'eb-badge-info' }}">{{ $post->kindLabel() }}</span>
                    @if($post->is_pinned)<span class="eb-badge eb-badge-warning">Pinned</span>@endif
                    <strong>{{ $post->title }}</strong>
                    <span class="eb-help-text">{{ $post->created_at->diffForHumans() }} · {{ $post->author?->name }}</span>
                </div>
                <p class="iu-margin-var-space-2-0">{{ $post->body }}</p>
                <form method="POST" action="{{ route('host.events.communication.posts.delete', [$event->id, $post->id]) }}" data-confirm="Remove this post from the feed?">
                    @csrf @method('DELETE')
                    <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Remove</button>
                </form>
            </div>
        @empty
            <x-empty-state icon="megaphone" title="No posts yet" description="Publish your first update — attendees see it on the event page instantly." />
        @endforelse
    </section>

    {{-- Pre-purchase attendee inquiries --}}
    <section class="eb-panel card" id="inquiries" aria-labelledby="inquiries-heading">
        <div class="eb-card-header card-header">
            <div>
                <h2 id="inquiries-heading" class="eb-card-title card-title">
                    Pre-purchase attendee questions
                    @if(($openInquiryCount ?? 0) > 0)
                        <span class="eb-badge eb-badge-warning iu-margin-left-var-space-2">{{ $openInquiryCount }} awaiting reply</span>
                    @endif
                </h2>
                <p class="eb-card-subtitle card-subtitle">Questions submitted from your public event page without exposing your organizer email address.</p>
            </div>
        </div>
        @forelse(($inquiries ?? collect()) as $inq)
            <div class="iu-border-top-1px-solid-var-color-border iu-padding-var-space-3-0" data-inquiry-row="{{ $inq->id }}">
                <div class="eb-cluster iu-justify-content-space-between iu-gap-var-space-2 iu-flex-wrap-wrap">
                    <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap">
                        <span class="eb-badge {{ $inq->status === 'replied' ? 'eb-badge-success' : ($inq->status === 'archived' ? 'eb-badge-secondary' : 'eb-badge-warning') }}">
                            {{ $inq->status === 'sent' ? 'Awaiting reply' : ucfirst($inq->status) }}
                        </span>
                        <strong>{{ $inq->subject }}</strong>
                        <span class="eb-help-text">from {{ $inq->sender_name }} ({{ $inq->sender_email }}) · {{ $inq->created_at?->diffForHumans() }}</span>
                    </div>
                    <div class="eb-cluster iu-gap-var-space-2">
                        @if($inq->status !== 'replied')
                            <form class="iu-margin-0" method="POST" action="{{ route('host.events.communication.inquiries.status', [$event->id, $inq->id]) }}">
                                @csrf
                                <input type="hidden" name="status" value="replied">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Mark replied</button>
                            </form>
                        @endif
                        @if($inq->status !== 'archived')
                            <form class="iu-margin-0" method="POST" action="{{ route('host.events.communication.inquiries.status', [$event->id, $inq->id]) }}">
                                @csrf
                                <input type="hidden" name="status" value="archived">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Archive</button>
                            </form>
                        @endif
                    </div>
                </div>
                <p class="iu-margin-var-space-2-0 iu-white-space-pre-line">{{ $inq->message }}</p>
                @if($inq->status !== 'archived')
                    <details class="iu-margin-top-var-space-2">
                        <summary class="eb-help-text iu-cursor-pointer iu-font-weight-600">Reply by email via EventBite</summary>
                        <form method="POST" action="{{ route('host.events.communication.inquiries.reply', [$event->id, $inq->id]) }}" class="eb-stack iu-gap-var-space-2 iu-margin-top-var-space-2">
                            @csrf
                            <x-form-field name="reply_message" label="Reply to {{ $inq->sender_name }}" type="textarea" :rows="3" :required="true" placeholder="Write your answer..." />
                            <div><button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Send reply</button></div>
                        </form>
                    </details>
                @endif
            </div>
        @empty
            <x-empty-state icon="mail" title="No pre-purchase questions yet" description="Questions submitted through the 'Ask the organizer' form on your event page appear here." />
        @endforelse
    </section>

    {{-- Delivery log --}}
    <section class="eb-panel card" aria-labelledby="log-heading">
        <div class="eb-card-header card-header"><div><h2 id="log-heading" class="eb-card-title card-title">Announcement deliveries</h2>
        <p class="eb-card-subtitle card-subtitle">Email and SMS queued for host announcements, with delivery status.</p></div></div>
        <x-data-table caption="Announcement deliveries" :columns="['When', 'Channel', 'Recipient', 'Title', 'Status']">
            @forelse($notifications as $n)
                <tr>
                    <td>{{ $n->created_at->diffForHumans() }}</td>
                    <td>{{ strtoupper($n->channel) }}</td>
                    <td class="eb-help-text">{{ $n->recipient }}</td>
                    <td>{{ $n->title }}</td>
                    <td><span class="eb-badge {{ $n->status === 'sent' || $n->status === 'delivered' ? 'eb-badge-success' : ($n->status === 'failed' ? 'eb-badge-danger' : 'eb-badge-warning') }}">{{ ucfirst($n->status) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5"><x-empty-state icon="mail" title="No announcements sent yet" description="Deliveries appear here after you notify attendees." /></td></tr>
            @endforelse
        </x-data-table>
    </section>
</div>
@endsection
