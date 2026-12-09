@extends('layouts.app')

@section('title', 'Attendees — ' . $eventModel->title . ' — EventBite')
@section('page-title', 'Attendees')

@section('content')
@php
    $displayName = fn ($o) => $o->is_guest_order ? ($o->guest_name ?: 'Guest') : ($o->customer_name ?: $o->user?->name ?? 'Customer');
    $displayEmail = fn ($o) => $o->is_guest_order ? $o->guest_email : ($o->email ?: $o->user?->email);
@endphp
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Attendees" :badge="$eventModel->title"
                   description="Everyone who bought tickets or ordered food for this event — accounts and guest checkout alike." />

    <div class="eb-grid-4">
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;"><div style="font-size:1.6rem;font-weight:800;">{{ $stats['total'] }}</div><div class="eb-help-text eb-m-0">Orders</div></div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;"><div style="font-size:1.6rem;font-weight:800;">{{ $stats['attended'] }}</div><div class="eb-help-text eb-m-0">Checked in</div></div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;"><div style="font-size:1.6rem;font-weight:800;">{{ $stats['accounts'] }}</div><div class="eb-help-text eb-m-0">Account holders</div></div>
        <div class="eb-panel card" style="padding: var(--space-4); text-align:center;"><div style="font-size:1.6rem;font-weight:800;">{{ $stats['guests'] }}</div><div class="eb-help-text eb-m-0">Guest checkout</div></div>
    </div>

    <div class="eb-panel card" style="padding: var(--space-4);">
        <form method="GET" class="eb-cluster" style="gap: var(--space-3); flex-wrap: wrap;">
            <input type="search" name="q" class="eb-input" style="flex:1;min-width:200px;" value="{{ $filters['q'] ?? '' }}" placeholder="Search name, email, order or ticket code" aria-label="Search attendees by name, email, order or ticket code">
            <select name="status" class="eb-input" style="width:auto;" aria-label="Filter by order status">
                <option value="">Any status</option>
                @foreach($statuses as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ ucfirst(str_replace('_', ' ', $s)) }}</option>@endforeach
            </select>
            <select name="attendance" class="eb-input" style="width:auto;" aria-label="Filter by attendance">
                <option value="">Any attendance</option>
                <option value="attended" @selected(($filters['attendance'] ?? '') === 'attended')>Checked in</option>
                <option value="not_attended" @selected(($filters['attendance'] ?? '') === 'not_attended')>Not checked in</option>
            </select>
            <button type="submit" class="eb-btn eb-btn-primary eb-btn-sm">Filter</button>
            <a href="{{ route('host.events.attendees.export', $eventModel->id) }}" class="eb-btn eb-btn-secondary eb-btn-sm">Export data</a>
            <a href="{{ route('host.events.badges', $eventModel->id) }}" class="eb-btn eb-btn-secondary eb-btn-sm" target="_blank" rel="noopener">Print name badges</a>
            <a href="{{ route('host.events.table-cards', $eventModel->id) }}" class="eb-btn eb-btn-secondary eb-btn-sm" target="_blank" rel="noopener">Print table cards</a>
        </form>
    </div>

    <div class="eb-panel card" style="padding: 0; overflow-x: auto;">
        <table class="eb-table" style="width:100%;">
            <thead>
                <tr><th scope="col">Attendee</th><th scope="col">Contact</th><th scope="col">Order</th><th scope="col">Status</th><th scope="col">Checked in</th><th scope="col">Placed</th></tr>
            </thead>
            <tbody>
                @forelse($orders as $o)
                    <tr>
                        <td><strong>{{ $displayName($o) }}</strong>@if($o->is_guest_order) <span class="eb-badge eb-badge-secondary">Guest</span>@endif</td>
                        <td>{{ $displayEmail($o) ?: '—' }}@if($o->customer_phone || $o->guest_phone)<br><small>{{ $o->customer_phone ?: $o->guest_phone }}</small>@endif</td>
                        <td><code>{{ $o->order_number }}</code>@if($o->ticket_code)<br><small>{{ $o->ticket_code }}</small>@endif</td>
                        <td><span class="eb-badge eb-badge-secondary">{{ ucfirst(str_replace('_', ' ', $o->status)) }}</span></td>
                        <td>{{ $o->checked_in_at ? $o->checked_in_at->format('M j, g:i A') : '—' }}</td>
                        <td>{{ $o->created_at?->format('M j, Y') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" style="text-align:center;padding:var(--space-6);color:var(--color-text-secondary);">No attendees match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $orders->links() }}</div>
</div>
@endsection
