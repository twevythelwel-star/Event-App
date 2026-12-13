@extends('layouts.app')

@section('title', 'Edit ' . $event->title . ' — EventBite')
@section('page-title', 'Edit event')

@php
    $menu = $event->menuItems()->withoutGlobalScopes()->orderBy('category')->orderBy('name')->get();
@endphp

@section('content')
<div class="eb-stack iu-gap-var-layout-section-gap">
    <x-page-header :title="$event->title"
                   :badge="ucfirst($event->status)"
                   description="Change details, tickets and the flyer. Publishing makes the event visible and lets people buy tickets."
                   :breadcrumbs="['Host dashboard' => route('host.dashboard'), $event->title => null]">
        <x-slot:actions>
            <x-button variant="secondary" size="sm" icon="eye" :href="route('events.preview', $event->id)">👁️ Preview</x-button>
            <x-button variant="ghost" size="sm" :href="route('events.show', $event->id)">View public page</x-button>
            <x-button variant="secondary" size="sm" icon="staff" :href="route('host.events.staff', $event->id)">Staff</x-button>
            @if($event->status === 'published')
                <form class="iu-display-inline" action="{{ route('events.toggle-ordering', $event->id) }}" method="POST">
                    @csrf
                    <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">{{ $event->is_ordering_open ? 'Close ordering' : 'Open ordering' }}</button>
                </form>
                <form class="iu-display-inline" action="{{ route('events.unpublish', $event->id) }}" method="POST"
                      data-confirm="Unpublish this event? It disappears from discovery and nobody can buy tickets until you publish it again.">
                    @csrf
                    <button type="submit" class="eb-btn eb-btn-destructive eb-btn-sm">Unpublish</button>
                </form>
            @else
                {{-- Publishing goes through the review screen and its readiness check. --}}
                <x-button variant="primary" size="sm" :href="route('events.review', $event->id)">Review and publish</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if($event->status !== 'published')
        @php
            $readiness = app(\App\Services\EventManagementService::class)->publicationReadiness($event, auth()->user());
            $missing = array_values(array_filter($readiness, fn ($i) => $i['critical']));
        @endphp
        <x-alert :type="$missing ? 'warning' : 'success'" :title="$missing ? 'Draft: ' . count($missing) . ' ' . \Illuminate\Support\Str::plural('thing', count($missing)) . ' to finish before publishing' : 'Ready to publish'">
            @if($missing)
                <ul class="iu-margin-4px-0-0 iu-padding-left-1-1rem">
                    @foreach(array_slice($missing, 0, 5) as $issue)
                        <li>{{ $issue['message'] }} <a href="{{ match ($issue['section']) { 'menu' => route('events.menu-studio', $event->id), 'requirements' => route('events.requirements', $event->id), 'identity' => route('host.compliance') . '#identity', default => '#studio-' . $issue['section'] } }}">Go there</a></li>
                    @endforeach
                </ul>
                @if(count($missing) > 5)<p class="iu-margin-4px-0-0">And {{ count($missing) - 5 }} more on the <a href="{{ route('events.review', $event->id) }}">review screen</a>.</p>@endif
            @else
                Everything needed is in place. <a href="{{ route('events.review', $event->id) }}">Review and publish</a>.
            @endif
            <span class="iu-display-block iu-margin-top-4px">This draft is visible only to you; nothing can be bought until it is published.</span>
        </x-alert>
    @endif

    @if($errors->any() && !$errors->has('error'))
        <x-alert type="error" title="Please check the highlighted fields">{{ $errors->count() === 1 ? $errors->first() : $errors->count() . ' fields need attention.' }}</x-alert>
    @endif

    <form action="{{ route('events.update', $event->id) }}" method="POST" enctype="multipart/form-data" class="eb-stack iu-gap-var-layout-section-gap">
        @csrf
        @method('PUT')
        @include('events.partials.form', ['event' => $event, 'paymentPolicy' => $paymentPolicy ?? null])

        <div class="eb-cluster iu-justify-content-space-between">
            <div>
                @if($event->flyer_path)
                    <button type="submit" form="delete-flyer-form" class="eb-btn eb-btn-ghost eb-btn-sm">Remove flyer</button>
                @endif
            </div>
            <div class="eb-cluster">
                <x-button variant="ghost" :href="route('host.dashboard')">Cancel</x-button>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save changes</button>
            </div>
        </div>
    </form>

    @include('events.partials.photo-gallery-manager', ['event' => $event])

    @php $scheduleCount = $event->activities()->count(); $lineupCount = $event->performers()->count(); @endphp
    <section class="eb-panel card eb-m-0" id="event-schedule" aria-labelledby="event-schedule-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="event-schedule-heading" class="eb-card-title card-title">Schedule & line-up</h2>
            <p class="eb-card-subtitle card-subtitle">{{ $scheduleCount }} {{ \Illuminate\Support\Str::plural('activity', $scheduleCount) }} · {{ $lineupCount }} on the line-up. Plan performances, DJ sets, speakers, food service and stages; attendees see the public schedule on the event page.</p>
        </div></div>
        <p class="eb-m-0"><a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('events.schedule-studio', $event->id) }}">Open schedule studio</a></p>
    </section>

    @php $seating = app(\App\Services\Events\SeatingService::class); $planAreas = $seating->areas($event)->count(); @endphp
    <section class="eb-panel card eb-m-0" id="event-venue" aria-labelledby="event-venue-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="event-venue-heading" class="eb-card-title card-title">Venue & seating</h2>
            <p class="eb-card-subtitle card-subtitle">{{ $planAreas }} {{ \Illuminate\Support\Str::plural('area', $planAreas) }} on the plan · seat selection {{ $seating->seatSelectionOpen($event) ? 'on' : 'off' }}. Lay out admission areas, VIP sections, tables, seats, food stations, vendor booths and restricted areas.</p>
        </div></div>
        <p class="eb-m-0"><a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('events.venue-designer', $event->id) }}">Open venue designer</a></p>
    </section>

    @php
        $codeCount = \App\Models\DiscountCode::where('event_id', $event->id)->count();
        $waiting = \App\Models\WaitlistEntry::where('event_id', $event->id)->where('status', 'waiting')->count();
    @endphp
    <section class="eb-panel card eb-m-0" id="event-ticketing" aria-labelledby="event-ticketing-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="event-ticketing-heading" class="eb-card-title card-title">Smarter ticketing</h2>
            <p class="eb-card-subtitle card-subtitle">{{ $codeCount }} discount {{ \Illuminate\Support\Str::plural('code', $codeCount) }} · {{ $waiting }} on the waitlist. Price steps, early-bird and group prices, limited releases, bundles, codes, promoters, complimentary tickets, transfers and waitlists.</p>
        </div></div>
        <p class="eb-m-0"><a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('events.ticketing', $event->id) }}">Open ticketing</a></p>
    </section>

    @php $pendingApps = \App\Models\VendorApplication::where('event_id', $event->id)->where('status', 'pending')->count(); $sponsorCount = \App\Models\EventSponsor::where('event_id', $event->id)->count(); @endphp
    <section class="eb-panel card eb-m-0" id="event-partners" aria-labelledby="event-partners-heading">
        <div class="eb-card-header card-header"><div>
            <h2 id="event-partners-heading" class="eb-card-title card-title">Vendors & sponsors</h2>
            <p class="eb-card-subtitle card-subtitle">Applications {{ $event->vendor_applications_open ? 'open' : 'closed' }} · {{ $pendingApps }} waiting for a decision · {{ $sponsorCount }} {{ \Illuminate\Support\Str::plural('sponsor', $sponsorCount) }}. Invite vendors and exhibitors, sell booths, and credit sponsors.</p>
        </div></div>
        <p class="eb-m-0"><a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('events.partners', $event->id) }}">Open vendors & sponsors</a></p>
    </section>

    <section class="eb-panel card eb-m-0" id="menu">
        <div class="eb-card-header card-header"><div>
            <h2 class="eb-card-title card-title">Menu ({{ $menu->count() }} items)</h2>
            <p class="eb-card-subtitle card-subtitle">Items customers can order with their tickets. Adding and editing menu items is not available on this page yet.</p>
        </div></div>
        <x-data-table caption="Menu items" :columns="['Item', 'Category', ['label' => 'Price', 'numeric' => true], 'Available']"
                      :empty="$menu->isEmpty()" empty-title="No menu items" empty-text="This event does not sell food yet.">
            @foreach($menu as $item)
                <tr>
                    <td><div class="eb-cluster iu-flex-wrap-nowrap iu-align-items-flex-start">
                        @if($photo = $item->responsiveImage())<x-responsive-image :image="$photo" alt="" sizes="40px" class="eb-option-thumb" width="40" height="40" />@endif
                        <div><div class="eb-fw-6">{{ $item->name }}</div>@if($item->description)<div class="eb-help-text">{{ \Illuminate\Support\Str::limit($item->description, 90) }}</div>@endif</div>
                    </div></td>
                    <td>{{ ucfirst((string) $item->category) }}</td>
                    <td class="eb-table-num">{{ $item->price_usd !== null ? '$' . number_format((float) $item->price_usd, 2) : '—' }}</td>
                    <td><span class="eb-badge {{ $item->is_active ? 'eb-badge-success' : '' }}">{{ $item->is_active ? 'On sale' : 'Hidden' }}</span></td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    @if($qr ?? null)
        @include('events.partials.event-qr')
    @endif

    @php($lifecycle = \App\Enums\EventLifecycle::of($event))
    @if($event->status === 'published' && $event->completed_at === null && in_array($lifecycle, [\App\Enums\EventLifecycle::LIVE, \App\Enums\EventLifecycle::COMPLETED], true))
        <section class="eb-card card" aria-labelledby="complete-event-heading">
            <div class="eb-card-header card-header"><div>
                <h2 id="complete-event-heading" class="eb-card-title card-title">Mark this event completed</h2>
                <p class="eb-card-subtitle card-subtitle">Events are completed automatically once their end time passes. If yours ended early or has no end time, mark it completed now. Ordering closes and the event shows as past. Tickets, orders and reviews are kept.</p>
            </div></div>
            <form action="{{ route('events.complete', $event->id) }}" method="POST"
                  data-confirm="Mark {{ $event->title }} completed? Ordering closes and this cannot be undone.">
                @csrf
                <div class="eb-form-group">
                    <label class="eb-label" for="complete-reason">Note (optional, kept in the audit log)</label>
                    <textarea id="complete-reason" name="reason" class="eb-input" rows="2" maxlength="500">{{ old('reason') }}</textarea>
                    @error('reason')<p class="eb-help-text iu-color-var-color-danger-var-color-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="eb-btn eb-btn-sm">Mark completed</button>
            </form>
        </section>
    @endif

    @if($event->status !== 'cancelled')
        <section class="eb-card card iu-border-color-var-color-danger-var-color-error" aria-labelledby="cancel-event-heading">
            <div class="eb-card-header card-header"><div>
                <h2 id="cancel-event-heading" class="eb-card-title card-title">Cancel this event</h2>
                <p class="eb-card-subtitle card-subtitle">Cancelling takes the event out of discovery and stops all ticket and food sales. It cannot be undone: to run it again, create a new event. Existing orders and tickets are kept so you can refund them.</p>
            </div></div>
            <form action="{{ route('events.cancel', $event->id) }}" method="POST"
                  data-confirm="Cancel {{ $event->title }}? This cannot be undone." data-confirm-destructive>
                @csrf
                <div class="eb-form-group">
                    <label class="eb-label" for="cancel-reason">Reason (kept in the audit log)</label>
                    <textarea id="cancel-reason" name="reason" class="eb-input" rows="2" minlength="5" maxlength="500" required>{{ old('reason') }}</textarea>
                    @error('reason')<p class="eb-help-text iu-color-var-color-danger-var-color-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="eb-btn eb-btn-destructive eb-btn-sm">Cancel event</button>
            </form>
        </section>
    @endif

    @if($event->flyer_path)
        <form id="delete-flyer-form" action="{{ route('events.flyer.remove', $event->id) }}" method="POST" hidden
              data-confirm="Remove the flyer? The event shows its default artwork until you upload another.">
            @csrf
            @method('DELETE')
        </form>
    @endif
</div>
@endsection
