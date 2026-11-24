@extends('layouts.app')

@section('title', 'Emergency command center — ' . $event->title . ' — EventBite')
@section('page-title', 'Emergency command center')

@section('content')
@php
    $sevBadge = fn (string $s) => match ($s) { 'critical' => 'eb-badge-danger', 'warning' => 'eb-badge-warning', 'watch' => 'eb-badge-info', default => 'eb-badge-neutral' };
    $contactsOld = old('contacts', collect($profile?->contacts ?? [])->map(fn ($c) => trim(($c['name'] ?? '').' | '.($c['role'] ?? '').' | '.($c['phone'] ?? ''), ' |'))->implode("\n"));
    $pointsOld = old('assembly_points', collect($profile?->assembly_points ?? [])->pluck('label')->implode("\n"));
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Emergency command center" :badge="$event->title"
                   description="Issue announcements, track acknowledgements, log incidents and keep emergency contacts current. This supplements — never replaces — calling emergency services.">
        <x-button variant="secondary" size="sm" :href="route('host.events.attendees', $event->id)">Attendees</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.live')">Live ops</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

    <x-alert type="warning" title="Supplement, not replacement">EventBite helps coordinate your team. For life-threatening emergencies always call your local emergency number first.</x-alert>

    <div class="eb-grid-4">
        <x-metric-card label="Checked in" :value="$checkedIn" :note="$venueCapacity ? $venueCapacity.' venue capacity' : 'Attendees admitted at the gate'" />
        <x-metric-card label="Paid orders" :value="$paidOrders" note="Settled orders for this event" />
        <x-metric-card label="Active staff" :value="$staff->count()" note="Assigned workers on shift" />
        <x-metric-card label="Open incidents" :value="$incidents->where('status', 'open')->count()" note="Awaiting resolution" />
    </div>

    @if($venueCapacity)
        @php $occPct = $venueCapacity > 0 ? round($checkedIn / $venueCapacity * 100) : 0; @endphp
        @if($occPct >= 100)
            <x-alert type="error" title="Venue at or over capacity">{{ number_format($checkedIn) }} checked in vs {{ number_format($venueCapacity) }} capacity ({{ $occPct }}%). Stop admissions and direct attendees to overflow areas.</x-alert>
        @elseif($occPct >= 80)
            <x-alert type="warning" title="Venue nearing capacity">{{ number_format($checkedIn) }} of {{ number_format($venueCapacity) }} capacity ({{ $occPct }}%). Monitor entry points.</x-alert>
        @endif
    @endif

    {{-- Announcements --}}
    <section class="eb-panel card" aria-labelledby="announce-heading">
        <div class="eb-card-header card-header">
            <div><h2 id="announce-heading" class="eb-card-title card-title">Emergency announcements</h2>
            <p class="eb-card-subtitle card-subtitle">Visible to staff on the worker terminal and to attendees on their ticket page for 12 hours. Acknowledgements are tracked per person.</p></div>
        </div>
        <form method="POST" action="{{ route('host.events.emergency.announce', $event->id) }}" class="eb-grid-2" style="gap: var(--space-3); margin-bottom: var(--space-4);">
            @csrf
            <x-form-field name="severity" label="Severity" type="select" :options="\App\Models\EventEmergencyAnnouncement::SEVERITIES" value="warning" required />
            <x-form-field name="audience" label="Audience" type="select" :options="\App\Models\EventEmergencyAnnouncement::AUDIENCES" value="all" required />
            <x-form-field name="title" label="Title" :value="old('title')" placeholder="e.g. Evacuate via north gates" required />
            <div style="display:flex;align-items:flex-end;"><button type="submit" class="eb-btn eb-btn-primary" style="width:100%;">Issue announcement</button></div>
            <div style="grid-column:1/-1;"><x-form-field name="message" label="Message" type="textarea" :value="old('message')" placeholder="Clear instructions for staff and attendees" required /></div>
        </form>
        @forelse($announcements as $a)
            <div style="border-top:1px solid var(--color-border); padding: var(--space-3) 0;">
                <div class="eb-cluster" style="gap: var(--space-2);">
                    <span class="eb-badge {{ $sevBadge($a->severity) }}">{{ $a->severityLabel() }}</span>
                    <strong>{{ $a->title }}</strong>
                    <span class="eb-help-text">{{ $a->created_at->diffForHumans() }} · {{ \App\Models\EventEmergencyAnnouncement::AUDIENCES[$a->audience] ?? $a->audience }} · by {{ $a->creator?->name }}</span>
                </div>
                <p style="margin: var(--space-2) 0;">{{ $a->message }}</p>
                <div class="eb-help-text">Acknowledged by {{ $a->acks_count }} {{ \Illuminate\Support\Str::plural('person', $a->acks_count) }}</div>
            </div>
        @empty
            <x-empty-state icon="megaphone" title="No announcements yet" description="Issue an announcement to reach staff and attendees during the event." />
        @endforelse
    </section>

    <div class="eb-grid-2">
        {{-- Incidents --}}
        <section class="eb-panel card" aria-labelledby="incidents-heading">
            <div class="eb-card-header card-header"><div><h2 id="incidents-heading" class="eb-card-title card-title">Incident log</h2>
            <p class="eb-card-subtitle card-subtitle">Medical, security, weather, lost attendees and other reports.</p></div></div>
            <form method="POST" action="{{ route('host.events.emergency.incidents.store', $event->id) }}" class="eb-stack" style="gap: var(--space-2); margin-bottom: var(--space-4);">
                @csrf
                <div class="eb-grid-2">
                    <x-form-field name="type" label="Type" type="select" :options="\App\Models\EventIncident::TYPES" required />
                    <x-form-field name="severity" label="Severity" type="select" :options="\App\Models\EventIncident::SEVERITIES" value="watch" required />
                </div>
                <x-form-field name="location" label="Location (optional)" :value="old('location')" placeholder="e.g. North gate, first aid tent" />
                <x-form-field name="description" label="What happened" type="textarea" :value="old('description')" required />
                <button type="submit" class="eb-btn eb-btn-secondary">Log incident</button>
            </form>
            @forelse($incidents as $i)
                <div style="border-top:1px solid var(--color-border); padding: var(--space-3) 0;">
                    <div class="eb-cluster" style="gap: var(--space-2);">
                        <span class="eb-badge {{ $sevBadge($i->severity) }}">{{ $i->severity }}</span>
                        <strong>{{ $i->typeLabel() }}</strong>
                        <span class="eb-badge {{ $i->status === 'open' ? 'eb-badge-warning' : 'eb-badge-success' }}">{{ ucfirst($i->status) }}</span>
                    </div>
                    <p style="margin: var(--space-2) 0;">{{ $i->description }}@if($i->location) <span class="eb-help-text">· {{ $i->location }}</span>@endif</p>
                    <div class="eb-help-text">Reported by {{ $i->reporter?->name }} {{ $i->created_at->diffForHumans() }}
                        @if($i->status === 'resolved')· resolved by {{ $i->resolver?->name }} @endif</div>
                    @if($i->status === 'open')
                        <form class="eb-mt-2" method="POST" action="{{ route('host.events.emergency.incidents.resolve', [$event->id, $i->id]) }}">
                            @csrf <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Mark resolved</button>
                        </form>
                    @endif
                </div>
            @empty
                <x-empty-state icon="clipboard" title="No incidents logged" description="Incidents reported by staff or supervisors appear here." />
            @endforelse
        </section>

        {{-- Profile --}}
        <section class="eb-panel card" aria-labelledby="profile-heading">
            <div class="eb-card-header card-header"><div><h2 id="profile-heading" class="eb-card-title card-title">Emergency profile</h2>
            <p class="eb-card-subtitle card-subtitle">Contacts, assembly points and procedures — visible to your team.</p></div></div>
            <form method="POST" action="{{ route('host.events.emergency.profile', $event->id) }}" class="eb-stack" style="gap: var(--space-3);">
                @csrf
                <x-form-field name="contacts" label="Emergency contacts (one per line: Name | Role | Phone)" type="textarea" :value="$contactsOld" />
                <x-form-field name="assembly_points" label="Assembly points (one per line)" type="textarea" :value="$pointsOld" />
                <x-form-field name="plan" label="Evacuation &amp; medical procedures" type="textarea" :value="old('plan', $profile?->plan)" />
                <button type="submit" class="eb-btn eb-btn-primary">Save profile</button>
            </form>
            @if($profile?->updated_at)<p class="eb-help-text">Last updated {{ $profile->updated_at->diffForHumans() }}.</p>@endif
        </section>
    </div>

    {{-- Lost & found --}}
    <section class="eb-panel card" aria-labelledby="lostfound-heading">
        <div class="eb-card-header card-header"><div><h2 id="lostfound-heading" class="eb-card-title card-title">Lost &amp; found</h2>
        <p class="eb-card-subtitle card-subtitle">Items turned in during the event. Track until claimed or disposed.</p></div></div>
        <form method="POST" action="{{ route('host.events.emergency.lost-found.store', $event->id) }}" class="eb-grid-2" style="gap: var(--space-3); margin-bottom: var(--space-4);">
            @csrf
            <x-form-field name="description" label="Item" :value="old('description')" placeholder="e.g. Black jacket, keys on ring" required />
            <x-form-field name="found_location" label="Found at" :value="old('found_location')" placeholder="e.g. North gate, table 12" />
            <x-form-field name="found_by_name" label="Found by (optional)" :value="old('found_by_name')" />
            <div style="display:flex;align-items:flex-end;"><button type="submit" class="eb-btn eb-btn-secondary" style="width:100%;">Log item</button></div>
            <div style="grid-column:1/-1;"><x-form-field name="notes" label="Notes (optional)" type="textarea" :value="old('notes')" placeholder="Distinguishing features, where it's held" /></div>
        </form>
        <x-data-table caption="Lost and found items" :columns="['Item', 'Found at', 'By', 'Status', 'Claimant', 'Actions']">
            @forelse($lostFound as $item)
                <tr>
                    <td>{{ $item->description }}@if($item->notes)<div class="eb-help-text">{{ $item->notes }}</div>@endif</td>
                    <td>{{ $item->found_location ?: '—' }}</td>
                    <td>{{ $item->found_by_name ?: ($item->reporter?->name ?? '—') }}</td>
                    <td><span class="eb-badge {{ $item->status === 'stored' ? 'eb-badge-warning' : 'eb-badge-success' }}">{{ $item->statusLabel() }}</span></td>
                    <td>@if($item->claimant_name){{ $item->claimant_name }}@if($item->claimant_contact)<div class="eb-help-text">{{ $item->claimant_contact }}</div>@endif @else — @endif</td>
                    <td>
                        @if($item->status === 'stored')
                            <form method="POST" action="{{ route('host.events.emergency.lost-found.update', [$event->id, $item->id]) }}" class="eb-cluster" style="gap: var(--space-1);">
                                @csrf
                                <input type="hidden" name="status" value="claimed">
                                <input class="eb-input" style="max-width:110px;" name="claimant_name" placeholder="Claimant" aria-label="Claimant name">
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Claimed</button>
                            </form>
                            <form method="POST" action="{{ route('host.events.emergency.lost-found.update', [$event->id, $item->id]) }}" style="margin-top:4px;">
                                @csrf <input type="hidden" name="status" value="disposed">
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Dispose</button>
                            </form>
                        @else
                            <span class="eb-help-text">{{ $item->resolved_at?->diffForHumans() }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6"><x-empty-state icon="search" title="No items logged" description="Log anything turned in at the event here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Staff roster --}}
    <section class="eb-panel card" aria-labelledby="staff-heading">
        <div class="eb-card-header card-header"><div><h2 id="staff-heading" class="eb-card-title card-title">Staff on shift</h2>
        <p class="eb-card-subtitle card-subtitle">Assigned workers who see announcements and can report incidents from the terminal.</p></div></div>
        <x-data-table caption="Event staff" :columns="['Name', 'Role', 'Station', 'Status']">
            @forelse($staff as $s)
                <tr><td>{{ $s->user?->name }}</td><td>{{ $s->worker_role }}</td><td>{{ $s->station_assignment ?: '—' }}</td><td><span class="eb-badge eb-badge-success">Active</span></td></tr>
            @empty
                <tr><td colspan="4"><x-empty-state icon="staff" title="No staff assigned" description="Assign workers from the event's Staff page." /></td></tr>
            @endforelse
        </x-data-table>
    </section>
</div>
@endsection
