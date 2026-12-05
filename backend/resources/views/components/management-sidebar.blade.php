{{--
    The one sidebar for every signed-in profile. Sections appear by role, so each profile sees only what it can
    open; every link goes to a page or to a section that exists on that page.
--}}
@props([
    'user' => null,
])

@php
    $authUser = $user ?? Auth::user();
    $isSystemAdmin = $authUser?->hasRole(\App\Enums\AccountType::SYSTEM_ADMIN) ?? false;
    $isAdmin = $authUser?->hasRole(\App\Enums\AccountType::ADMINISTRATOR) ?? false;
    $isHost = $authUser?->hasRole(\App\Enums\AccountType::EVENT_HOST) ?? false;

    // Staff duty: one link per event whose terminal this person can open right now.
    $dutyEvents = collect();
    if ($authUser) {
        $dutyEvents = \App\Models\EventWorkerAssignment::withoutGlobalScopes()
            ->where('user_id', $authUser->id)
            ->with(['event' => fn ($q) => $q->withoutGlobalScopes()])
            ->get()
            ->filter(fn ($assignment) => $assignment->isCurrentlyActive() && $assignment->event)
            ->unique('event_id')
            ->values();
    }

    $link = fn (bool $active) => 'eb-sidebar-link' . ($active ? ' active' : '');
@endphp

<nav class="eb-sidebar-nav sidebar-nav" aria-label="Main navigation">
    <div class="eb-nav-section-title nav-section-title">Discover</div>
    <a href="{{ route('events.index') }}" class="{{ $link(request()->routeIs('events.index', 'events.show', 'home')) }}" @if(request()->routeIs('events.index')) aria-current="page" @endif>
        <x-icon name="events" size="md" />
        <span>Events</span>
    </a>

    @auth
        @if($isHost || $isSystemAdmin)
            @php
                // Contextual hosting nav: which areas are relevant depends on the organizer's
                // actual events. Flags are cached briefly so this stays cheap on every page.
                $hostCaps = \Illuminate\Support\Facades\Cache::remember("hostnav.{$authUser->id}", 300, function () use ($authUser, $isSystemAdmin) {
                    if ($isSystemAdmin) {
                        return ['events' => true, 'published' => true, 'food' => true];
                    }
                    $orgIds = \App\Models\OrganizerUser::where('user_id', $authUser->id)->where('is_active', true)->pluck('organizer_id');
                    if ($orgIds->isEmpty()) {
                        return ['events' => false, 'published' => false, 'food' => false];
                    }
                    $base = fn () => \App\Models\Event::withoutGlobalScopes()->whereIn('organizer_id', $orgIds)->whereNull('deleted_at');

                    return [
                        'events' => $base()->exists(),
                        'published' => $base()->where('status', 'published')->exists(),
                        'food' => $base()->where('supports_food_ordering', '!=', false)->exists(),
                    ];
                });
                $dash = route('host.dashboard');
            @endphp

            <div class="eb-nav-section-title nav-section-title">Hosting</div>
            <a href="{{ $dash }}" class="{{ $link(request()->routeIs('host.dashboard')) }}" @if(request()->routeIs('host.dashboard')) aria-current="page" @endif>
                <x-icon name="dashboard" size="md" />
                <span>Overview</span>
            </a>

            <div class="eb-nav-section-title nav-section-title">My events</div>
            @if($hostCaps['events'])
                <a href="{{ $dash }}#events" class="eb-sidebar-link"><x-icon name="events" size="md" /><span>All events</span></a>
                <a href="{{ $dash }}#upcoming" class="eb-sidebar-link"><x-icon name="calendar" size="md" /><span>Upcoming</span></a>
            @endif
            <a href="{{ route('events.create') }}" class="{{ $link(request()->routeIs('events.create', 'events.create.*')) }}" @if(request()->routeIs('events.create', 'events.create.*')) aria-current="page" @endif>
                <x-icon name="plus" size="md" />
                <span>Create event</span>
            </a>
            <a href="{{ route('events.create.wizard') }}" class="{{ $link(request()->routeIs('events.create.wizard')) }}" @if(request()->routeIs('events.create.wizard')) aria-current="page" @endif>
                <x-icon name="sparkles" size="md" />
                <span>Quick setup</span>
            </a>
            <a href="{{ route('event-series.index') }}" class="{{ $link(request()->routeIs('event-series.*')) }}" @if(request()->routeIs('event-series.*')) aria-current="page" @endif>
                <x-icon name="calendar" size="md" />
                <span>Event series</span>
            </a>

            @if($hostCaps['events'])
                <div class="eb-nav-section-title nav-section-title">Orders &amp; fulfillment</div>
                <a href="{{ $dash }}#orders" class="eb-sidebar-link"><x-icon name="orders" size="md" /><span>Orders</span></a>
                @if($hostCaps['food'])
                    <a href="{{ $dash }}#forecast" class="eb-sidebar-link"><x-icon name="utensils" size="md" /><span>Food to prepare</span></a>
                @endif
                <a href="{{ $dash }}#activity" class="eb-sidebar-link"><x-icon name="clock" size="md" /><span>Recent activity</span></a>
                @if($hostCaps['published'])
                    <a href="{{ route('host.live') }}" class="{{ $link(request()->routeIs('host.live', 'host.live.*')) }}" @if(request()->routeIs('host.live', 'host.live.*')) aria-current="page" @endif>
                        <x-icon name="monitor" size="md" />
                        <span>Live event</span>
                    </a>
                @endif

                <div class="eb-nav-section-title nav-section-title">Money</div>
                <a href="{{ $dash }}#review" class="eb-sidebar-link"><x-icon name="payment" size="md" /><span>Payments to review</span></a>
                <a href="{{ route('host.settlements') }}" class="{{ $link(request()->routeIs('host.settlements')) }}" @if(request()->routeIs('host.settlements')) aria-current="page" @endif>
                    <x-icon name="payment" size="md" />
                    <span>Settlements &amp; payouts</span>
                </a>
                <a href="{{ route('host.tax-summary') }}" class="{{ $link(request()->routeIs('host.tax-summary')) }}" @if(request()->routeIs('host.tax-summary')) aria-current="page" @endif>
                    <x-icon name="reports" size="md" />
                    <span>Sales &amp; tax summary</span>
                </a>
                <a href="{{ $dash }}#finances" class="eb-sidebar-link"><x-icon name="chart" size="md" /><span>Finances</span></a>
                <a href="{{ $dash }}#analytics" class="eb-sidebar-link"><x-icon name="reports" size="md" /><span>Analytics</span></a>

                <div class="eb-nav-section-title nav-section-title">People</div>
                <a href="{{ $dash }}#workers" class="eb-sidebar-link"><x-icon name="staff" size="md" /><span>Staff</span></a>
                <a href="{{ route('host.live.staff') }}" class="{{ $link(request()->routeIs('host.live.staff')) }}" @if(request()->routeIs('host.live.staff')) aria-current="page" @endif>
                    <x-icon name="chart" size="md" />
                    <span>Staff performance</span>
                </a>

                <div class="eb-nav-section-title nav-section-title">Marketing</div>
                <a href="{{ route('host.reward-campaigns') }}" class="{{ $link(request()->routeIs('host.reward-campaigns*')) }}" @if(request()->routeIs('host.reward-campaigns*')) aria-current="page" @endif>
                    <x-icon name="heart" size="md" />
                    <span>Reward campaigns</span>
                </a>
                <a href="{{ route('host.ai-copilot') }}" class="{{ $link(request()->routeIs('host.ai-copilot')) }}" @if(request()->routeIs('host.ai-copilot')) aria-current="page" @endif>
                    <x-icon name="sparkles" size="md" />
                    <span>AI co-pilot</span>
                </a>
            @endif

            <div class="eb-nav-section-title nav-section-title">Compliance</div>
            <a href="{{ route('host.compliance') }}" class="{{ $link(request()->routeIs('host.compliance')) }}" @if(request()->routeIs('host.compliance')) aria-current="page" @endif>
                <x-icon name="shield" size="md" />
                <span>Compliance &amp; verification</span>
            </a>
        @endif

        @if($dutyEvents->isNotEmpty())
            <div class="eb-nav-section-title nav-section-title">Staff duty</div>
            @foreach($dutyEvents as $assignment)
                @php $active = request()->routeIs('worker.terminal') && (string) request()->route('event')?->id === (string) $assignment->event_id; @endphp
                <a href="{{ route('worker.terminal', $assignment->event_id) }}" class="{{ $link($active) }}" @if($active) aria-current="page" @endif>
                    <x-icon name="checkin" size="md" />
                    <span>{{ \Illuminate\Support\Str::limit($assignment->event->title, 26) }}</span>
                </a>
            @endforeach
        @endif

        @if($isAdmin || $isSystemAdmin)
            <div class="eb-nav-section-title nav-section-title">Administration</div>
            @can(\App\Support\AdminAuthorization::ACCESS)
                <a href="{{ route('admin.console.overview') }}" class="eb-sidebar-link">
                    <x-icon name="shield" size="md" />
                    <span>Admin console</span>
                </a>
            @endcan
            <a href="{{ route('admin.host-applications') }}" class="{{ $link(request()->routeIs('admin.host-applications')) }}" @if(request()->routeIs('admin.host-applications')) aria-current="page" @endif>
                <x-icon name="users" size="md" />
                <span>Host applications</span>
            </a>
        @endif

        <div class="eb-nav-section-title nav-section-title">My account</div>
        <a href="{{ route('attendee.dashboard') }}" class="{{ $link(request()->routeIs('attendee.dashboard', 'tickets.show')) }}" @if(request()->routeIs('attendee.dashboard')) aria-current="page" @endif>
            <x-icon name="tickets" size="md" />
            <span>My tickets &amp; orders</span>
        </a>
        <a href="{{ route('wallet.index') }}" class="{{ $link(request()->routeIs('wallet.*')) }}" @if(request()->routeIs('wallet.*')) aria-current="page" @endif>
            <x-icon name="wallet" size="md" />
            <span>My wallet</span>
        </a>
        @if($isHost)
            <a href="{{ route('host.business') }}" class="{{ $link(request()->routeIs('host.business*')) }}" @if(request()->routeIs('host.business*')) aria-current="page" @endif>
                <x-icon name="chart" size="md" />
                <span>Business Suite</span>
            </a>
        @endif
        @if(!$isHost && !$isAdmin && !$isSystemAdmin)
            <a href="{{ route('host.apply') }}" class="{{ $link(request()->routeIs('host.apply')) }}" @if(request()->routeIs('host.apply')) aria-current="page" @endif>
                <x-icon name="calendar" size="md" />
                <span>Become a host</span>
            </a>
        @endif
        <a href="{{ route('settings.show') }}" class="{{ $link(request()->routeIs('settings.show')) }}" @if(request()->routeIs('settings.show')) aria-current="page" @endif>
            <x-icon name="settings" size="md" />
            <span>Settings</span>
        </a>
    @else
        <div class="eb-nav-section-title nav-section-title">Account</div>
        <a href="{{ route('login') }}" class="{{ $link(request()->routeIs('login')) }}" id="sidebarLoginLink">
            <x-icon name="login" size="md" />
            <span>Log in</span>
        </a>
        <a href="{{ route('register') }}" class="{{ $link(request()->routeIs('register')) }}" id="sidebarRegisterLink">
            <x-icon name="plus" size="md" />
            <span>Create account</span>
        </a>
    @endauth
</nav>
