@extends('layouts.app')

@section('title', $product->name . ' — EventBite')
@section('page-title', $product->name)

@section('content')
<div class="eb-stack" style="gap: var(--space-4); max-width: 720px; margin: 0 auto;">
    <a href="{{ route('wallet.index') }}" class="eb-help-text" style="text-decoration: none;">← My wallet</a>

    <section class="eb-panel" style="padding: clamp(20px, 5vw, 44px); text-align: center;">
        <p class="eb-text-label" style="letter-spacing: 0.16em; text-transform: uppercase; color: var(--color-text-secondary); margin: 0 0 var(--space-2);">{{ $product->organizer?->name }}</p>
        <h1 style="font-size: clamp(20px, 3.5vw, 28px); margin: 0 0 var(--space-1);">{{ $product->name }}</h1>
        <p style="color: var(--color-text-secondary); margin: 0 0 var(--space-4);">
            {{ $product->valid_from->format('M j, Y') }} – {{ $product->valid_until->format('M j, Y') }}
            · admits you once per covered event
        </p>

        @if($pass->isActive())
            <div class="eb-ticket-qr-frame" style="display:inline-block; padding: var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-md, 12px); background: #fff;">
                {!! \App\Support\QrCode::svg($pass->token, 220, 'QR code for ' . $product->name) !!}
            </div>
            <p class="eb-help-text" style="margin: var(--space-3) 0 0;">Show this code at the gate. It works once per covered event.</p>
        @else
            <x-alert type="error" title="Pass revoked">This pass is no longer valid for admission. Contact the organizer.</x-alert>
        @endif
    </section>

    <section class="eb-panel card" aria-labelledby="covered-heading">
        <div class="eb-card-header card-header"><div><h2 id="covered-heading" class="eb-card-title card-title">Covered events</h2>
        <p class="eb-card-subtitle card-subtitle">Published events inside the pass window. Already-admitted events are marked.</p></div></div>
        <x-data-table caption="Events covered by this pass" :columns="['Event', 'Date', 'Status']">
            @forelse($covered as $e)
                <tr>
                    <td><a href="{{ route('events.show', $e->id) }}">{{ $e->title }}</a></td>
                    <td>{{ $e->event_date_iso ? \Illuminate\Support\Carbon::parse($e->event_date_iso)->format('M j, Y') : '—' }}</td>
                    <td>
                        @if(in_array($e->id, $redeemedEventIds, true))
                            <span class="eb-badge eb-badge-success">Admitted</span>
                        @else
                            <span class="eb-badge eb-badge-info">Covered</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="3"><x-empty-state icon="events" title="No covered events yet" description="Events published inside the pass window will appear here." /></td></tr>
            @endforelse
        </x-data-table>
    </section>
</div>
@endsection
