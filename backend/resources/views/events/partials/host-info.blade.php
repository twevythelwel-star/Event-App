            @php
                $hostOrganizer = $event->organizer_id
                    ? \App\Models\Organizer::whereKey($event->organizer_id)->where('status', 'active')->first(['id', 'slug', 'name'])
                    : null;
            @endphp
            <div class="card-navy" id="host-information">
                <div class="iu-display-flex iu-align-items-center iu-justify-content-space-between iu-gap-14px iu-flex-wrap-wrap iu-margin-bottom-14px">
                    <div class="iu-display-flex iu-align-items-center iu-gap-14px">
                        <div class="iu-width-48px iu-height-48px iu-border-radius-14px iu-background-linear-gradient-135deg-rgba-199-255-69-0-22-0-rgba-139-92-246-0-28-100 iu-border-1px-solid-var-color-accent-border iu-box-shadow-inset-0-1px-0-rgba-255-255-255-0-2-0-4px-12px-rgba-2-6-14-0-4 iu-display-flex iu-align-items-center iu-justify-content-center iu-font-size-20px iu-font-weight-900 iu-color-var-color-accent">
                            {{ mb_substr($event->organizer_name ?: 'EventBite', 0, 1) }}
                        </div>
                        <div>
                            <div class="iu-font-size-10px iu-text-transform-uppercase iu-letter-spacing-0-05em iu-color-var-color-text-muted iu-font-weight-700">Host Information</div>
                            <h2 class="eb-text-section-title iu-margin-2px-0-0">
                                @if($hostOrganizer && $hostOrganizer->slug)
                                    <a class="iu-color-inherit iu-text-decoration-none" href="{{ route('organizers.show', $hostOrganizer->slug) }}">{{ $event->organizer_name ?? $hostOrganizer->name }}</a>
                                @else
                                    {{ $event->organizer_name ?? 'EventBite Host' }}
                                @endif
                            </h2>
                            <div class="iu-font-size-11px iu-color-var-color-text-secondary iu-font-weight-600">Event organizer</div>
                        </div>
                    </div>
                    @if($hostOrganizer && $hostOrganizer->slug)
                        <a href="{{ route('organizers.show', $hostOrganizer->slug) }}" class="eb-btn eb-btn-ghost eb-btn-sm">View organizer profile →</a>
                    @endif
                </div>

                <div class="eb-cluster iu-display-flex iu-flex-wrap-wrap iu-gap-10px iu-align-items-center">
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
                        <a href="tel:{{ $event->organizer_phone }}" class="btn-glass iu-font-size-12px iu-padding-6px-14px">
                            <x-icon name="phone" size="sm" />
                            <span>{{ $event->organizer_phone }}</span>
                        </a>
                    @endif
                    @if(!empty($event->organizer_whatsapp))
                        <a href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $event->organizer_whatsapp) }}" target="_blank" rel="noopener" class="btn-glass iu-font-size-12px iu-padding-6px-14px iu-color-var-color-success-text">
                            <x-icon name="whatsapp" size="sm" />
                            <span>WhatsApp Host</span>
                        </a>
                    @endif
                    <a href="#ask-the-organizer" class="btn-glass iu-font-size-12px iu-padding-6px-14px">
                        <x-icon name="mail" size="sm" />
                        <span>Ask Organizer</span>
                    </a>
                </div>
            </div>

            @include('events.partials.inquiry-form')
