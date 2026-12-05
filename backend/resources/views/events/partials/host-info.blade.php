            @php
                $hostOrganizer = $event->organizer_id
                    ? \App\Models\Organizer::whereKey($event->organizer_id)->where('status', 'active')->first(['id', 'slug', 'name'])
                    : null;
            @endphp
            <div class="card-navy" id="host-information">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; margin-bottom: 14px;">
                    <div style="display: flex; align-items: center; gap: 14px;">
                        <div style="width: 48px; height: 48px; border-radius: 14px; background: linear-gradient(135deg, rgba(199, 255, 69, 0.22) 0%, rgba(139, 92, 246, 0.28) 100%); border: 1px solid var(--color-accent-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.2), 0 4px 12px rgba(2, 6, 14, 0.4); display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 900; color: var(--color-accent);">
                            {{ mb_substr($event->organizer_name ?: 'EventBite', 0, 1) }}
                        </div>
                        <div>
                            <div style="font-size: 10px; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-muted); font-weight: 700;">Host Information</div>
                            <h2 class="eb-text-section-title" style="margin: 2px 0 0;">
                                @if($hostOrganizer && $hostOrganizer->slug)
                                    <a href="{{ route('organizers.show', $hostOrganizer->slug) }}" style="color: inherit; text-decoration: none;">{{ $event->organizer_name ?? $hostOrganizer->name }}</a>
                                @else
                                    {{ $event->organizer_name ?? 'EventBite Host' }}
                                @endif
                            </h2>
                            <div style="font-size: 11px; color: var(--color-text-secondary); font-weight: 600;">Event organizer</div>
                        </div>
                    </div>
                    @if($hostOrganizer && $hostOrganizer->slug)
                        <a href="{{ route('organizers.show', $hostOrganizer->slug) }}" class="eb-btn eb-btn-ghost eb-btn-sm">View organizer profile →</a>
                    @endif
                </div>

                <div class="eb-cluster" style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
                    @auth
                        @if($event->organizer_id)
                            <form method="POST" action="{{ route('organizers.follow.toggle', $event->organizer_id) }}">
                                @csrf
                                <button type="submit" class="eb-btn {{ ($followingOrganizer ?? false) ? 'eb-btn-secondary' : 'eb-btn-primary' }} eb-btn-sm">
                                    {{ ($followingOrganizer ?? false) ? 'Following ✓ — get notified of new events' : 'Follow organizer' }}
                                </button>
                            </form>
                            <a href="{{ route('calendar.organizer.feed', $event->organizer_id) }}" class="eb-btn eb-btn-ghost eb-btn-sm" title="Subscribe in your calendar app">All their events (.ics)</a>
                        @endif
                    @else
                        <a href="{{ route('login') }}" class="eb-btn eb-btn-secondary eb-btn-sm">Follow organizer</a>
                    @endauth
                    @if(!empty($event->organizer_phone))
                        <a href="tel:{{ $event->organizer_phone }}" class="btn-glass" style="font-size: 12px; padding: 6px 14px;">
                            <x-icon name="phone" size="sm" />
                            <span>{{ $event->organizer_phone }}</span>
                        </a>
                    @endif
                    @if(!empty($event->organizer_whatsapp))
                        <a href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $event->organizer_whatsapp) }}" target="_blank" rel="noopener" class="btn-glass" style="font-size: 12px; padding: 6px 14px; color: var(--color-success-text);">
                            <x-icon name="whatsapp" size="sm" />
                            <span>WhatsApp Host</span>
                        </a>
                    @endif
                    @if(!empty($event->organizer_email))
                        <a href="mailto:{{ $event->organizer_email }}" class="btn-glass" style="font-size: 12px; padding: 6px 14px;">
                            <x-icon name="mail" size="sm" />
                            <span>{{ $event->organizer_email }}</span>
                        </a>
                    @endif
                </div>
            </div>

            @include('events.partials.inquiry-form')
