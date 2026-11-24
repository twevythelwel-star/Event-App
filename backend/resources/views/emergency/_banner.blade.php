{{-- Active emergency announcements for an event. Include with ['event' => $eventModelOrId, 'audience' => 'attendees'|'staff']. --}}
@php
    $emEvent = $event ?? null;
    $emEventId = is_object($emEvent) ? ($emEvent->id ?? null) : $emEvent;
    $emAnnouncements = $emEventId ? \App\Models\EventEmergencyAnnouncement::activeForEvent((string) $emEventId, $audience ?? 'attendees') : collect();
    $emUserId = auth()->id();
@endphp
@if($emAnnouncements->isNotEmpty())
    <div class="eb-stack" style="gap: var(--space-2); margin-bottom: var(--space-4);" role="alert">
        @foreach($emAnnouncements as $ann)
            @php $emAcked = $emUserId && \App\Models\EventEmergencyAck::where('announcement_id', $ann->id)->where('user_id', $emUserId)->exists(); @endphp
            <div class="eb-panel" style="padding: var(--space-3) var(--space-4); border-left: 4px solid {{ $ann->severity === 'critical' ? 'var(--color-danger, #dc2626)' : ($ann->severity === 'warning' ? 'var(--color-warning, #d97706)' : 'var(--color-info, #0284c7)') }};">
                <div class="eb-cluster" style="gap: var(--space-2);">
                    <strong>{{ $ann->title }}</strong>
                    <span class="eb-badge {{ $ann->severity === 'critical' ? 'eb-badge-danger' : ($ann->severity === 'warning' ? 'eb-badge-warning' : 'eb-badge-info') }}">{{ $ann->severityLabel() }}</span>
                </div>
                <p style="margin: var(--space-2) 0;">{{ $ann->message }}</p>
                @auth
                    @if($emAcked)
                        <span class="eb-help-text">✓ Acknowledged</span>
                    @else
                        <form class="eb-m-0" method="POST" action="{{ route('events.emergency.ack', [$emEventId, $ann->id]) }}">
                            @csrf
                            <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Acknowledge</button>
                        </form>
                    @endif
                @endauth
            </div>
        @endforeach
    </div>
@endif
