@extends('layouts.app')

@section('title', 'Passes — EventBite')
@section('page-title', 'Membership & season passes')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header title="Passes" badge="Membership · Season · Multi-event"
                   description="Sell or issue passes that admit the holder once per covered event — same organizer, event date inside the validity window.">
        <x-button variant="secondary" size="sm" :href="route('host.business')">Business Suite</x-button>
        <x-button variant="secondary" size="sm" :href="route('host.dashboard')">Dashboard</x-button>
    </x-page-header>

    @if(session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error"><ul style="margin:4px 0 0;padding-left:1.1rem;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif

    <p class="eb-help-text eb-m-0">
        Passes are credentials, not payments — admission is verified at the gate exactly like a ticket.
        Paid self-serve checkout is on the roadmap; today you issue passes to registered attendees by email.
    </p>

    {{-- New product --}}
    @if($organizers->isNotEmpty())
    <section class="eb-panel card" aria-labelledby="newpass-heading">
        <div class="eb-card-header card-header"><div><h2 id="newpass-heading" class="eb-card-title card-title">New pass product</h2>
        <p class="eb-card-subtitle card-subtitle">Defines what a pass covers: every published event by the organizer dated inside the window.</p></div></div>
        <form method="POST" action="{{ route('host.passes.products.store') }}" class="eb-grid-3" style="gap: var(--space-3);">
            @csrf
            <x-form-field name="organizer_id" label="Organization" type="select" :options="$organizers->pluck('name','id')->all()" required />
            <x-form-field name="name" label="Pass name" :value="old('name')" placeholder="e.g. Summer Season Pass" required />
            <x-form-field name="price_minor" label="Price (cents — 0 for complimentary)" type="number" min="0" :value="old('price_minor', 0)" />
            <x-form-field name="currency" label="Currency" :value="old('currency', 'USD')" maxlength="3" />
            <x-form-field name="valid_from" label="Valid from" type="date" :value="old('valid_from')" required />
            <x-form-field name="valid_until" label="Valid until" type="date" :value="old('valid_until')" required />
            <x-form-field name="max_redemptions" label="Max admissions (optional)" type="number" min="1" :value="old('max_redemptions')" help="Blank = once per covered event." />
            <div style="grid-column:1/-1;"><x-form-field name="description" label="Description (optional)" type="textarea" :value="old('description')" /></div>
            <div style="grid-column:1/-1;"><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Create pass product</button></div>
        </form>
    </section>
    @endif

    {{-- Products --}}
    <section class="eb-panel card" aria-labelledby="products-heading">
        <div class="eb-card-header card-header"><div><h2 id="products-heading" class="eb-card-title card-title">Pass products</h2></div></div>
        <x-data-table caption="Pass products" :columns="['Pass', 'Organization', 'Window', 'Price', 'Issued', 'Status', 'Actions']">
            @forelse($products as $p)
                <tr>
                    <td><strong>{{ $p->name }}</strong>@if($p->description)<div class="eb-help-text">{{ $p->description }}</div>@endif
                        @if($p->max_redemptions)<div class="eb-help-text">Max {{ $p->max_redemptions }} admissions</div>@endif</td>
                    <td>{{ $p->organizer?->name }}</td>
                    <td>{{ $p->valid_from->format('M j, Y') }} – {{ $p->valid_until->format('M j, Y') }}</td>
                    <td>{{ $p->price_minor === 0 ? 'Free' : \App\Support\Money::formatMinor($p->price_minor, $p->currency) }}</td>
                    <td>{{ $p->purchases_count }}</td>
                    <td><span class="eb-badge {{ $p->is_active ? 'eb-badge-success' : 'eb-badge-neutral' }}">{{ $p->is_active ? 'Active' : 'Inactive' }}</span></td>
                    <td>
                        <div class="eb-cluster" style="gap: var(--space-2);">
                            <form method="POST" action="{{ route('host.passes.products.toggle', $p->id) }}">@csrf
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">{{ $p->is_active ? 'Deactivate' : 'Activate' }}</button></form>
                            <form method="POST" action="{{ route('host.passes.issue', $p->id) }}" class="eb-cluster" style="gap: var(--space-1);">@csrf
                                <input class="eb-input" style="max-width:190px;" type="email" name="email" placeholder="attendee@email.com" required aria-label="Attendee email">
                                <button class="eb-btn eb-btn-secondary eb-btn-sm" type="submit">Issue</button></form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7"><x-empty-state icon="ticket" title="No pass products yet" description="Create a membership or season pass above." /></td></tr>
            @endforelse
        </x-data-table>
    </section>

    {{-- Recent issues --}}
    <section class="eb-panel card" aria-labelledby="issued-heading">
        <div class="eb-card-header card-header"><div><h2 id="issued-heading" class="eb-card-title card-title">Issued passes</h2></div></div>
        <x-data-table caption="Issued passes" :columns="['Pass', 'Holder', 'Issued', 'Status', 'Actions']">
            @forelse($recentPurchases as $pu)
                <tr>
                    <td>{{ $pu->product?->name }}</td>
                    <td>{{ $pu->holder?->name }}<div class="eb-help-text">{{ $pu->holder?->email }}</div></td>
                    <td>{{ $pu->created_at->diffForHumans() }}</td>
                    <td><span class="eb-badge {{ $pu->status === 'active' ? 'eb-badge-success' : 'eb-badge-danger' }}">{{ ucfirst($pu->status) }}</span></td>
                    <td>
                        @if($pu->status === 'active')
                            <form method="POST" action="{{ route('host.passes.revoke', $pu->id) }}">@csrf
                                <button class="eb-btn eb-btn-ghost eb-btn-sm" type="submit">Revoke</button></form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><x-empty-state icon="users" title="No passes issued yet" description="Issue a pass to a registered attendee from the products table." /></td></tr>
            @endforelse
        </x-data-table>
    </section>
</div>
@endsection
