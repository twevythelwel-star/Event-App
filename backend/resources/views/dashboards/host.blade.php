@extends('layouts.app')

@section('title', 'Host dashboard — EventBite')
@section('page-title', 'Host dashboard')

@php
    $eventTitles = collect($events ?? [])->pluck('title', 'id');
    // Times are shown in each event's own timezone, labelled (as on the customer's ticket), not the server's UTC.
    $eventZones = collect($events ?? [])->mapWithKeys(fn ($e) => [$e->id => $e->timezone ?: 'America/New_York']);
    $atEvent = fn ($time, ?string $eventId) => $time ? $time->copy()->setTimezone($eventZones[$eventId] ?? 'America/New_York')->format('M j, g:i A T') : '';
    $money = fn ($order) => \App\Support\Money::ofMinor((int) $order->total_minor, $order->currency ?: 'USD')->display();
@endphp

@push('head')
<style>.eb-compliance a:not([class]) { color: var(--color-accent); text-decoration: underline; text-underline-offset: 2px; font-weight: 600; }</style>
@endpush

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Host dashboard"
        badge="Event host"
        description="Your events, orders waiting on you, food to prepare and the staff working your events.">
        <x-slot:actions>
            <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                <x-button variant="secondary" size="sm" icon="payment" href="#review">Payments to review ({{ $pending_verification_count ?? 0 }})</x-button>
                <x-button variant="secondary" size="sm" :href="route('host.audience')">Audience</x-button>
                <x-button variant="secondary" size="sm" :href="route('host.passes')">Passes</x-button>
                <x-button variant="secondary" size="sm" icon="utensils" href="#forecast">Food forecast</x-button>
                <x-button variant="secondary" size="sm" icon="staff" href="#workers">Staff</x-button>
                <x-button variant="secondary" size="sm" :href="route('events.create.wizard')">Quick setup</x-button>
                <x-button variant="primary" icon="plus" :href="route('events.create')">Create event</x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    @php
        // Onboarding checklist: computed from data the dashboard already loaded, so it
        // reflects real progress (drafts, publications, compliance) without extra queries.
        $onboardingSteps = [
            ['label' => 'Take the guided event-creation tour', 'done' => (bool) session('host_wizard_seen'), 'url' => route('events.create.wizard')],
            ['label' => 'Create your first event draft', 'done' => ($total_events ?? 0) > 0, 'url' => route('events.create.wizard')],
            ['label' => 'Confirm your identity and host compliance', 'done' => ($compliance['account']['tone'] ?? 'success') === 'success', 'url' => route('host.compliance')],
            ['label' => 'Publish your first event', 'done' => collect($events ?? [])->where('status', 'published')->isNotEmpty(), 'url' => ($total_events ?? 0) > 0 ? route('host.dashboard') . '#events' : route('events.create.wizard')],
        ];
        $onboardingRemaining = collect($onboardingSteps)->where('done', false)->count();
    @endphp
    @if($onboardingRemaining > 0)
        <section class="eb-onboarding-card" aria-labelledby="host-onboarding-title">
            <h2 id="host-onboarding-title">Getting started — {{ $onboardingRemaining }} {{ \Illuminate\Support\Str::plural('step', $onboardingRemaining) }} to go</h2>
            <p>New to hosting? The <a href="{{ route('events.create.wizard') }}">quick setup wizard</a> walks you through a first event in about five minutes. These milestones unlock as you go — each one is a real milestone, not a tutorial you have to click through.</p>
            <ul class="eb-onboarding-steps">
                @foreach($onboardingSteps as $step)
                    <li class="{{ $step['done'] ? 'is-done' : '' }}">
                        <span class="eb-onboarding-check" aria-hidden="true">{{ $step['done'] ? '✓' : '' }}</span>
                        @if($step['done'])<span>{{ $step['label'] }}</span>@else<a href="{{ $step['url'] }}">{{ $step['label'] }}</a>@endif
                    </li>
                @endforeach
            </ul>
            <x-button variant="primary" size="sm" :href="route('events.create.wizard')">Start the quick setup</x-button>
        </section>
    @endif

    {{-- Unified Quick-Jump Section Pill Navigation --}}
    <nav class="eb-dashboard-nav-pills" aria-label="Host dashboard sections">
        <a href="#kpis" class="eb-dashboard-nav-pill">
            <x-icon name="dashboard" size="sm" />
            <span>Overview</span>
        </a>
        <a href="#events" class="eb-dashboard-nav-pill">
            <x-icon name="events" size="sm" />
            <span>My events</span>
            <span class="eb-dashboard-nav-pill-count">{{ $total_events ?? 0 }}</span>
        </a>
        <a href="#upcoming" class="eb-dashboard-nav-pill">
            <x-icon name="calendar" size="sm" />
            <span>Upcoming</span>
            <span class="eb-dashboard-nav-pill-count">{{ collect($upcoming_events ?? [])->count() }}</span>
        </a>
        <a href="#attention" class="eb-dashboard-nav-pill">
            <x-icon name="alert" size="sm" />
            <span>Needs attention</span>
            <span class="eb-dashboard-nav-pill-count">{{ ($pending_verification_count ?? 0) + ($pending_refund_count ?? 0) + ($pending_cancellation_count ?? 0) }}</span>
        </a>
        <a href="#analytics" class="eb-dashboard-nav-pill">
            <x-icon name="reports" size="sm" />
            <span>Analytics</span>
        </a>
        <a href="#finances" class="eb-dashboard-nav-pill">
            <x-icon name="payment" size="sm" />
            <span>Payments &amp; payouts</span>
        </a>
        <a href="#forecast" class="eb-dashboard-nav-pill">
            <x-icon name="utensils" size="sm" />
            <span>Food &amp; fulfillment</span>
            <span class="eb-dashboard-nav-pill-count">{{ $prep_with_buffer ?? 0 }}</span>
        </a>
        <a href="#workers" class="eb-dashboard-nav-pill">
            <x-icon name="staff" size="sm" />
            <span>Staff</span>
            <span class="eb-dashboard-nav-pill-count">{{ $active_workers_count ?? 0 }}</span>
        </a>
        <a href="{{ route('host.settlements') }}" class="eb-dashboard-nav-pill">
            <x-icon name="payment" size="sm" />
            <span>Settlements</span>
        </a>
        <a href="{{ route('host.live') }}" class="eb-dashboard-nav-pill">
            <x-icon name="monitor" size="sm" />
            <span>Live event</span>
        </a>
    </nav>

    {{-- Command-center KPIs --}}
    <section id="kpis" class="eb-grid-4" aria-label="Key metrics">
        <x-metric-card label="Revenue received" :value="$primary_revenue ?? '—'" :note="($primary_currency ?? 'USD') . ' confirmed · per-currency detail below'" href="#finances" />
        <x-metric-card label="Tickets sold" :value="$total_tickets_sold ?? 0" :note="($paid_orders_count ?? 0) . ' paid · ' . ($unpaid_orders_count ?? 0) . ' awaiting payment'" href="#orders" />
        <x-metric-card label="Tickets left" :value="($tickets_remaining ?? null) === null ? '—' : number_format($tickets_remaining)" :note="($tickets_remaining ?? null) === null ? 'No fixed limits on upcoming events' : 'Across your upcoming published events'" href="#events" />
        <x-metric-card label="Orders" :value="$total_orders ?? 0" :note="($checked_in_count ?? 0) . ' attendees checked in'" href="#orders" />
        <x-metric-card label="Checked in" :value="$checked_in_count ?? 0" note="Attendees scanned at the gate" href="#orders" />
        <x-metric-card label="Food fulfilled" :value="$fulfilled_portions ?? 0" :note="($sold_portions ?? 0) . ' portions sold · ' . ($prep_with_buffer ?? 0) . ' to prepare'" href="#forecast" />
        <x-metric-card label="Payments to review" :value="$pending_verification_count ?? 0" note="Transfers and confirmations waiting on you" href="#attention" />
        <x-metric-card label="Events" :value="$total_events ?? 0" note="All your events, any status" href="#events" />
    </section>

    {{-- Needs attention: everything waiting on a host decision, in one strip --}}
    <section id="attention" class="eb-stack" aria-labelledby="attention-heading">
        <div class="eb-section-header">
            <div>
                <h2 id="attention-heading" class="eb-text-section-title eb-m-0">Needs attention</h2>
                <p class="eb-text-supporting eb-m-0">Decisions and deadlines waiting on you, across every event.</p>
            </div>
        </div>
        <div class="eb-grid-4">
            <a href="#review" class="eb-card" style="padding: var(--space-4); color: inherit; text-decoration: none;">
                <div class="eb-help-text">Payments to verify</div>
                <div style="font-size: 1.6rem; font-weight: 800;">{{ $pending_verification_count ?? 0 }}</div>
                <div class="eb-help-text">Transfers customers say they sent</div>
            </a>
            <a href="#refund-requests" class="eb-card" style="padding: var(--space-4); color: inherit; text-decoration: none;">
                <div class="eb-help-text">Refund requests</div>
                <div style="font-size: 1.6rem; font-weight: 800;">{{ $pending_refund_count ?? 0 }}</div>
                <div class="eb-help-text">Waiting for your decision</div>
            </a>
            <a href="#cancellations" class="eb-card" style="padding: var(--space-4); color: inherit; text-decoration: none;">
                <div class="eb-help-text">Cancellations</div>
                <div style="font-size: 1.6rem; font-weight: 800;">{{ $pending_cancellation_count ?? 0 }}</div>
                <div class="eb-help-text">Policy requests to review</div>
            </a>
            <a href="#forecast" class="eb-card" style="padding: var(--space-4); color: inherit; text-decoration: none;">
                <div class="eb-help-text">Food to prepare</div>
                <div style="font-size: 1.6rem; font-weight: 800;">{{ $prep_with_buffer ?? 0 }}</div>
                <div class="eb-help-text">Portions plus your buffer</div>
            </a>
        </div>
    </section>

    <div class="eb-grid-2">
        {{-- Upcoming events --}}
        <section id="upcoming" class="eb-stack" aria-labelledby="upcoming-heading">
            <div class="eb-section-header">
                <div>
                    <h2 id="upcoming-heading" class="eb-text-section-title eb-m-0">Upcoming events</h2>
                    <p class="eb-text-supporting eb-m-0">Your next published events, soonest first.</p>
                </div>
                <x-button variant="secondary" size="sm" icon="plus" :href="route('events.create')">New event</x-button>
            </div>
            @php $upcomingRows = collect($upcoming_events ?? []); @endphp
            @if($upcomingRows->isEmpty())
                <x-empty-state icon="events" title="No published events yet" description="Publish an event and it appears here with its sales at a glance."
                    :action-href="route('events.create.wizard')" action-label="Start the quick setup" />
            @else
                <div class="eb-stack" style="gap: var(--space-3);">
                    @foreach($upcomingRows as $row)
                        @php
                            $ev = $row['event'];
                            $perf = $event_performance[$ev->id] ?? null;
                            $evDate = $row['ts'] ? \Illuminate\Support\Carbon::createFromTimestamp($row['ts'])->setTimezone($ev->timezone ?: 'America/New_York') : null;
                        @endphp
                        <article class="eb-card" style="padding: var(--space-3) var(--space-4);">
                            <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                                <div style="min-width: 0;">
                                    <a href="{{ route('events.edit', $ev->id) }}" style="font-weight: 700; color: var(--color-text-primary);">{{ $ev->title }}</a>
                                    <div class="eb-help-text">
                                        {{ $evDate?->format('D, M j \a\t g:i A') ?? ($ev->date_str ?: 'Date TBA') }}
                                        @if($ev->venue_name) · {{ $ev->venue_name }}@endif
                                    </div>
                                </div>
                                <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                                    @if($perf)<span class="eb-badge eb-badge-neutral">{{ $perf['tickets_sold'] }} sold · {{ $perf['confirmed_revenue_formatted'] }}</span>@endif
                                    <x-status-indicator :status="$ev->status" />
                                    <x-button variant="ghost" size="sm" :href="route('events.edit', $ev->id)">Manage</x-button>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Recent activity --}}
        <section id="activity" class="eb-stack" aria-labelledby="activity-heading">
            <div class="eb-section-header">
                <div>
                    <h2 id="activity-heading" class="eb-text-section-title eb-m-0">Recent activity</h2>
                    <p class="eb-text-supporting eb-m-0">Latest orders and gate check-ins across your events.</p>
                </div>
            </div>
            @php $activityRows = collect($recent_activity ?? []); @endphp
            @if($activityRows->isEmpty())
                <x-empty-state icon="clock" title="No activity yet" description="Orders and check-ins appear here as they happen." />
            @else
                <ol class="eb-stack" style="gap: var(--space-2); margin: 0; padding: 0; list-style: none;">
                    @foreach($activityRows as $item)
                        <li class="eb-card" style="padding: var(--space-2) var(--space-3); display: flex; justify-content: space-between; gap: var(--space-3); align-items: baseline;">
                            <div style="min-width: 0;">
                                <div class="eb-fw-6">{{ $item['label'] }}</div>
                                <div class="eb-help-text">{{ ($event_titles ?? [])[$item['event_id']] ?? 'Event' }} · {{ $item['detail'] }}</div>
                            </div>
                            <span class="eb-help-text" style="white-space: nowrap;">{{ $atEvent($item['at'], $item['event_id']) }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>

    {{-- Compliance and verification --}}
    @if(!empty($compliance))
        @php
            $tone = $compliance['account']['tone'];
            $badgeClass = ['success' => 'eb-badge-success', 'warning' => 'eb-badge-warning', 'error' => 'eb-badge-error'][$tone] ?? 'eb-badge-info';
            $policyCount = collect($compliance['policies'])->whereNotIn('state', ['accepted', 'optional'])->count();
            $tiles = [
                ['label' => 'Identity', 'value' => $compliance['identity']['label'], 'anchor' => 'identity', 'ok' => $compliance['identity']['tone'] === 'success'],
                ['label' => 'Acknowledgements due', 'value' => count($compliance['acknowledgements']), 'anchor' => 'acknowledgements', 'ok' => count($compliance['acknowledgements']) === 0],
                ['label' => 'Policy updates', 'value' => $policyCount, 'anchor' => 'policies', 'ok' => $policyCount === 0],
                ['label' => 'Events needing information', 'value' => count($compliance['events_needing_information']), 'anchor' => 'events-needing', 'ok' => count($compliance['events_needing_information']) === 0],
                ['label' => 'Licences and permits', 'value' => count($compliance['documents']), 'anchor' => 'documents', 'ok' => true],
                ['label' => 'Expiring in ' . \App\Services\Compliance\HostComplianceOverview::EXPIRY_WINDOW_DAYS . ' days', 'value' => count($compliance['expiring']), 'anchor' => 'expiring', 'ok' => count($compliance['expiring']) === 0],
            ];
        @endphp
        <section id="compliance" class="eb-card eb-stack eb-compliance" aria-labelledby="dash-compliance-title" style="padding: 1.25rem; gap: 0.75rem;">
            <div class="eb-cluster" style="justify-content: space-between; align-items: flex-start; gap: 0.75rem;">
                <div>
                    <h2 id="dash-compliance-title" class="eb-text-section-title eb-m-0">Compliance and verification</h2>
                    <p class="eb-text-supporting" style="margin: 0.2rem 0 0;">
                        <span class="eb-badge {{ $badgeClass }}">{{ $compliance['account']['label'] }}</span>
                        {{ $compliance['account']['summary'] }}
                    </p>
                </div>
                <x-button :variant="$tone === 'success' ? 'secondary' : 'primary'" :href="route('host.compliance')">Open compliance</x-button>
            </div>
            <div class="eb-grid-3" style="gap: 0.5rem;">
                @foreach($tiles as $tile)
                    <a href="{{ route('host.compliance') }}#{{ $tile['anchor'] }}" class="eb-card" style="padding: 0.6rem 0.8rem; color: inherit; text-decoration: none;">
                        <div class="eb-help-text">{{ $tile['label'] }}</div>
                        <div class="eb-fw-7"><span aria-hidden="true">{{ $tile['ok'] ? '✓' : '!' }}</span> {{ $tile['value'] }}</div>
                    </a>
                @endforeach
            </div>
            @if($compliance['account']['todo'])
                <ul style="margin: 0; padding-left: 1.1rem;">
                    @foreach($compliance['account']['todo'] as $todo)
                        <li>{{ $todo['text'] }} <a href="{{ $todo['url'] }}">Go there</a></li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    {{-- Event Performance & Management --}}
    <section id="events" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Your events &amp; performance</h2>
                <p class="eb-text-supporting eb-m-0">Track ticket sales, food portions, and confirmed revenue per event, or edit details, menus, and staff.</p>
            </div>
        </div>
        <x-data-table caption="Your events" :columns="['Event', 'Where & When', 'Status', 'Ordering', ['label' => 'Performance', 'numeric' => true], ['label' => 'Actions', 'numeric' => true]]"
                      :empty="collect($events ?? [])->isEmpty()" empty-title="No events yet" empty-text="Create your first event to start selling tickets and taking food orders.">
            @foreach($events ?? [] as $event)
                @php
                    $perf = $event_performance[$event->id] ?? [
                        'orders_count' => 0,
                        'paid_orders_count' => 0,
                        'tickets_sold' => 0,
                        'food_portions' => 0,
                        'confirmed_revenue_formatted' => \App\Support\Money::formatMinor(0, $event->currency ?: 'USD'),
                    ];
                @endphp
                <tr>
                    <td>
                        <div class="eb-cluster" style="flex-wrap: nowrap;">
                            <div style="width: 44px; height: 44px; border-radius: var(--radius-sm); overflow: hidden; background: var(--color-background-secondary); border: 1px solid var(--color-border); flex-shrink: 0;">
                                @if($event->display_image_url)
                                    <x-responsive-image :image="$event->coverImage()" alt="" sizes="44px" style="width: 100%; height: 100%;" />
                                @endif
                            </div>
                            <div>
                                <a href="{{ route('events.show', $event->id) }}" style="font-weight: 700; color: var(--color-text-primary);">{{ $event->title }}</a>
                                @if($event->category)<div class="eb-help-text">{{ $event->category }}</div>@endif
                            </div>
                        </div>
                    </td>
                    <td>
                        <div>{{ $event->venue_name ?: 'Venue to be announced' }}</div>
                        <div class="eb-help-text">{{ $event->date_str ?: 'Date TBA' }}{{ $event->time_str ? ' · ' . $event->time_str : '' }}</div>
                    </td>
                    <td><x-status-indicator :status="$event->status ?? 'draft'" /></td>
                    <td>
                        <span class="eb-badge {{ $event->is_ordering_open ? 'eb-badge-success' : '' }}">{{ $event->is_ordering_open ? 'Open' : 'Closed' }}</span>
                    </td>
                    <td class="eb-table-num">
                        <div class="eb-text-price" style="font-size: 0.92rem;">{{ $perf['confirmed_revenue_formatted'] }}</div>
                        <div class="eb-help-text">{{ $perf['tickets_sold'] }} tickets · {{ $perf['food_portions'] }} meals · {{ $perf['orders_count'] }} orders</div>
                    </td>
                    <td class="eb-table-num">
                        <div class="eb-cluster" style="gap: var(--space-1); flex-wrap: wrap;">
                            <x-button variant="secondary" size="sm" :href="route('events.edit', $event->id)">Manage</x-button>
                            <x-button variant="ghost" size="sm" :href="route('events.ticketing', $event->id)">Tickets</x-button>
                            <x-button variant="ghost" size="sm" :href="route('events.menu-studio', $event->id)">Menu</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.staff', $event->id)">Staff</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.attendees', $event->id)">Attendees</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.attendees.export', $event->id)">Export</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.reviews', $event->id)">Reviews</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.finances', $event->id)">Finances</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.emergency', $event->id)">Emergency</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.inventory', $event->id)">Inventory</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.communication', $event->id)">Comms</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.insights', $event->id)">Insights</x-button>
                            <x-button variant="ghost" size="sm" :href="route('host.events.translations', $event->id)">Languages</x-button>
                            <form method="POST" action="{{ route('events.duplicate', $event->id) }}" data-confirm="Create a draft copy of &quot;{{ $event->title }}&quot;? Orders and sales are not copied.">
                                @csrf
                                <x-button type="submit" variant="ghost" size="sm">Duplicate</x-button>
                            </form>
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    {{-- Ticket Sales Charts & Order Analytics --}}
    <div id="analytics" class="eb-grid-2">
        @php $chartDays = (int) request()->query('days', 0); @endphp
        <div class="eb-cluster" style="grid-column: 1 / -1; gap: 10px; flex-wrap: wrap; align-items: center;">
            <span class="eb-text-label" id="reporting-period-label">Reporting period (KPIs, finances and analytics):</span>
            @foreach([0 => 'All time', 7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'] as $d => $lbl)
                <a href="{{ request()->fullUrlWithQuery(['days' => $d]) }}#analytics"
                   class="eb-badge {{ $chartDays === $d ? 'eb-badge-success' : 'eb-badge-neutral' }}"
                   @if($chartDays === $d) aria-current="true" @endif>{{ $lbl }}</a>
            @endforeach
            <span class="eb-help-text">Operational queues — payments to review, refunds and food prep — always show everything outstanding.</span>
        </div>
        <section class="eb-panel card eb-m-0" aria-labelledby="ticket-sales-chart-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="ticket-sales-chart-heading" class="eb-card-title card-title">Ticket sales chart</h2>
                    <p class="eb-card-subtitle card-subtitle">Settled ticket volume by tier across your active events.</p>
                </div>
                <span class="eb-badge eb-badge-success">{{ $total_tickets_sold ?? 0 }} Sold</span>
            </div>

            @php
                $tierRows = collect($ticket_sales_by_tier ?? []);
                $maxTierSold = max(1, (int) $tierRows->max('sold'));
            @endphp
            @if($tierRows->isEmpty())
                <x-empty-state icon="tickets" title="No paid ticket sales yet" description="Ticket sales bars appear here as soon as orders are verified." />
            @else
                <x-chart kind="sales" :url="route('host.dashboard.chart-data', ['days' => $chartDays])" title="Settled revenue & 7-day forecast" :height="'240px'" exportable />
                <x-chart kind="orders" :url="route('host.dashboard.chart-data', ['days' => $chartDays])" title="Orders per day" :height="'200px'" />
            @endif
            <details style="margin-top: .75rem;">
                <summary class="eb-help-text" style="cursor:pointer;">Tier breakdown (all time)</summary>
                <div class="eb-chart-stack" style="margin-top:.5rem;">
                    @foreach($tierRows as $tRow)
                        @php $barPct = (int) round(($tRow['sold'] / $maxTierSold) * 100); @endphp
                        <div class="eb-chart-row">
                            <div class="eb-chart-row-head">
                                <span class="eb-chart-row-title">{{ $tRow['tier_name'] }} <span class="eb-help-text">· {{ $tRow['event_title'] }}</span></span>
                                <span class="eb-chart-row-meta">{{ $tRow['sold'] }} sold</span>
                            </div>
                            <div class="eb-progress-track">
                                <div class="eb-progress-fill" style="width: {{ max(6, $barPct) }}%;"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </details>
        </section>

        <section class="eb-panel card eb-m-0" aria-labelledby="order-analytics-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="order-analytics-heading" class="eb-card-title card-title">Order analytics</h2>
                    <p class="eb-card-subtitle card-subtitle">Order settlement funnel and payment method distribution across {{ $total_orders ?? 0 }} orders.</p>
                </div>
            </div>

            @if(!empty($payment_method_breakdown))
                <div class="eb-mt-4">
                    <span class="eb-text-label" style="display: block; margin-bottom: 0.45rem;">By payment method</span>
                    <div class="eb-cluster" style="gap: 0.45rem;">
                        @foreach($payment_method_breakdown as $pmRow)
                            <span class="eb-badge eb-badge-neutral">{{ $pmRow['label'] }}: {{ $pmRow['count'] }} ({{ $pmRow['percent'] }}%)</span>
                        @endforeach
                    </div>
                </div>
            @endif

            <x-chart kind="status" :url="route('host.dashboard.chart-data', ['days' => $chartDays])" title="Order status mix" :height="'220px'" />
            <details style="margin-top:.75rem;">
                <summary class="eb-help-text" style="cursor:pointer;">Status breakdown detail</summary>
                <div class="eb-chart-stack" style="margin-top:.5rem;">
                    @foreach(($order_status_breakdown ?? []) as $sRow)
                        <div class="eb-chart-row">
                            <div class="eb-chart-row-head">
                                <span class="eb-chart-row-title">{{ $sRow['label'] }}</span>
                                <span class="eb-chart-row-meta">{{ $sRow['count'] }} ({{ $sRow['percent'] }}%)</span>
                            </div>
                            <div class="eb-progress-track">
                                <div class="eb-progress-fill {{ $sRow['tone'] === 'emerald' ? 'eb-progress-fill--emerald' : ($sRow['tone'] === 'amber' ? 'eb-progress-fill--amber' : 'eb-progress-fill--sky') }}" style="width: {{ $sRow['percent'] }}%;"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </details>
        </section>
    </div>

    {{-- Payments waiting for a decision --}}
    <section id="review" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Payments to review</h2>
                <p class="eb-text-supporting eb-m-0">Check the reference against your account before verifying. Tickets are issued only once a payment is verified.</p>
            </div>
        </div>
        <p id="review-result" role="status" aria-live="polite" class="eb-help-text" hidden></p>
        <x-data-table caption="Payments to review" :columns="['Order', 'Event', 'Customer', 'Method and reference', ['label' => 'Amount', 'numeric' => true], 'Status', ['label' => 'Decision', 'numeric' => true]]"
                      :empty="collect($review_orders ?? [])->isEmpty()" empty-title="Nothing to review" empty-text="Zelle, Cash App, and bank transfer confirmations that customers submit appear here.">
            @foreach($review_orders ?? [] as $order)
                <tr>
                    <td style="font-family: var(--font-mono);">{{ $order->order_number }}</td>
                    <td>{{ $eventTitles[$order->event_id] ?? '—' }}</td>
                    <td>{{ $order->customer_name }}</td>
                    <td>
                        <div>{{ \App\Support\PaymentStatusPresenter::methodLabel((string) $order->method) }}</div>
                        <div class="eb-help-text">
                            {{ $order->payment_reference ? 'Ref. ' . $order->payment_reference : 'No reference given' }}{{ $order->sender_name ? ' · from ' . $order->sender_name : '' }}
                        </div>
                    </td>
                    <td class="eb-table-num">{{ $money($order) }}</td>
                    <td><x-status-indicator :status="$order->status" /></td>
                    <td class="eb-table-num" style="white-space: nowrap;">
                        <button type="button" class="eb-btn eb-btn-primary eb-btn-sm" data-payment-decision="paid" data-order="{{ $order->id }}" data-number="{{ $order->order_number }}">Verify</button>
                        <button type="button" class="eb-btn eb-btn-destructive eb-btn-sm" data-payment-decision="rejected" data-order="{{ $order->id }}" data-number="{{ $order->order_number }}">Reject</button>
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    {{-- Cancellation decisions and manual refund completion --}}
    <section id="cancellations" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Cancellations and refunds</h2>
                <p class="eb-text-supporting eb-m-0">Review event-policy requests. A paid cancellation stays open until its refund is recorded.</p>
            </div>
        </div>
        @forelse($cancellation_requests ?? [] as $cancellation)
            @php $cancelOrder = $cancellation->order; @endphp
            @if($cancelOrder)
                <article class="eb-card eb-stack" style="gap: 10px;">
                    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                        <strong>#{{ $cancelOrder->order_number }} · {{ $cancelOrder->event?->title ?? 'Event' }} · {{ $cancelOrder->customer_name }}</strong>
                        <span>Request: {{ str_replace('_', ' ', $cancellation->status) }} · Order: {{ str_replace('_', ' ', $cancelOrder->status) }}</span>
                    </div>
                    <p class="eb-text-supporting eb-m-0">Customer reason: {{ $cancellation->customer_reason ?: 'No reason supplied' }}</p>
                    @if($cancellation->status === 'pending')
                        <form method="POST" action="{{ route('host.cancellations.review', $cancellation->id) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            @csrf
                            <select name="decision" required aria-label="Cancellation decision"><option value="approved">Approve</option><option value="rejected">Reject</option></select>
                            <input name="reason" required maxlength="500" placeholder="Decision reason" aria-label="Decision reason">
                            <button class="eb-btn eb-btn-primary eb-btn-sm" type="submit">Save decision</button>
                        </form>
                    @endif
                    @if(in_array($cancellation->status, ['approved', 'partially_refunded'], true) && (int) $cancelOrder->refunded_minor < (int) $cancelOrder->amount_paid_minor)
                        @php $providerPaymentExists = \App\Models\Payment::where('order_id', $cancelOrder->id)->where('status', \App\Models\Payment::SUCCEEDED)->exists(); @endphp
                        @if($providerPaymentExists)
                            <p role="status" class="eb-help-text">A provider refund must be processed and confirmed by its provider integration. Manual refund recording is disabled for this order.</p>
                        @else
                        <form method="POST" action="{{ route('host.cancellations.refund', $cancellation->id) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            @csrf
                            <input name="amount" required type="number" min="0.01" step="0.01" max="{{ \App\Support\Money::ofMinor((int) $cancelOrder->amount_paid_minor - (int) $cancelOrder->refunded_minor, $cancelOrder->currency)->toMajorNumber() }}" placeholder="Refund amount" aria-label="Refund amount">
                            <input name="reason" required maxlength="500" placeholder="Refund reason" aria-label="Refund reason">
                            <input name="refund_reference" required maxlength="128" placeholder="Completed receipt / transfer reference" aria-label="Completed refund reference">
                            <button class="eb-btn eb-btn-secondary eb-btn-sm" type="submit">Record completed refund</button>
                        </form>
                        @endif
                    @endif
                    @if($cancellation->review_reason)<p class="eb-text-supporting eb-m-0">Review: {{ $cancellation->review_reason }}</p>@endif
                </article>
            @endif
        @empty
            <x-empty-state icon="receipt" title="No cancellation requests" description="Customer requests for your events will appear here." />
        @endforelse
    </section>

    {{-- Customer refund requests (approve executes the refund via the provider or manual ledger) --}}
    <section id="refund-requests" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Refund requests</h2>
                <p class="eb-text-supporting eb-m-0">Customers ask for money back here. Approving executes the refund — online orders refund through Stripe automatically.</p>
            </div>
        </div>
        @forelse($refund_requests ?? [] as $refundRequest)
            @php $rrOrder = $refundRequest->order; @endphp
            @if($rrOrder)
                <article class="eb-card eb-stack" style="gap: 10px;">
                    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                        <strong>#{{ $rrOrder->order_number }} · {{ $rrOrder->event?->title ?? 'Event' }} · {{ $rrOrder->customer_name }}</strong>
                        <span>Request: {{ str_replace('_', ' ', $refundRequest->status) }} · {{ \App\Support\Money::formatMinor((int) $refundRequest->amount_minor, $refundRequest->currency) }}</span>
                    </div>
                    <p class="eb-text-supporting eb-m-0">Customer reason: {{ $refundRequest->reason }}</p>
                    @if($refundRequest->status === \App\Models\RefundRequest::PENDING)
                        <form method="POST" action="{{ route('host.refund-requests.review', $refundRequest->id) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            @csrf
                            <input type="hidden" name="decision" value="approved">
                            <input name="reason" required maxlength="500" placeholder="Approval note (optional context for the customer)" aria-label="Approval reason">
                            <button class="eb-btn eb-btn-primary eb-btn-sm" type="submit">Approve &amp; refund</button>
                        </form>
                        <form method="POST" action="{{ route('host.refund-requests.review', $refundRequest->id) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            @csrf
                            <input type="hidden" name="decision" value="denied">
                            <input name="reason" required maxlength="500" placeholder="Why is this refund declined?" aria-label="Denial reason">
                            <button class="eb-btn eb-btn-destructive eb-btn-sm" type="submit">Deny</button>
                        </form>
                    @else
                        <p class="eb-help-text eb-m-0">Approved — the refund is being processed or has completed.</p>
                    @endif
                    @if($refundRequest->decision_reason)<p class="eb-text-supporting eb-m-0">Review: {{ $refundRequest->decision_reason }}</p>@endif
                </article>
            @endif
        @empty
            <x-empty-state icon="receipt" title="No refund requests" description="Customer refund requests for your events will appear here." />
        @endforelse
    </section>

    {{-- Recent orders --}}
    <section id="orders" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Recent orders</h2>
                <p class="eb-text-supporting eb-m-0">The ten newest orders across your events.</p>
            </div>
        </div>
        <x-data-table caption="Recent orders" :columns="['Order', 'Event', 'Customer', 'Method', ['label' => 'Total', 'numeric' => true], 'Status', 'Placed']"
                      :empty="collect($recent_orders ?? [])->isEmpty()" empty-title="No orders yet" empty-text="Orders appear here as soon as customers check out.">
            @foreach($recent_orders ?? [] as $order)
                <tr>
                    <td style="font-family: var(--font-mono);">{{ $order->order_number }}</td>
                    <td>{{ $eventTitles[$order->event_id] ?? '—' }}</td>
                    <td>{{ $order->customer_name }}</td>
                    <td>{{ ucwords(str_replace('_', ' ', (string) $order->method)) }}</td>
                    <td class="eb-table-num">{{ $money($order) }}</td>
                    <td><x-status-indicator :status="$order->status" /></td>
                    <td class="eb-help-text">{{ $atEvent($order->created_at, $order->event_id) }}</td>
                </tr>
            @endforeach
        </x-data-table>
    </section>

    <div class="eb-grid-2">
        {{-- Money --}}
        <section id="finances" class="eb-panel card eb-m-0">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Money</h2>
                    <p class="eb-card-subtitle card-subtitle">Per currency. Unverified transfers are counted as still owed, never as received.</p>
                </div>
            </div>
            @forelse(($financials ?? []) as $code => $sum)
                @if(count($financials) > 1)<h3 class="eb-text-label" style="margin: var(--space-3) 0 var(--space-2);">{{ $code }}</h3>@endif
                <dl class="eb-grid-2" style="gap: var(--space-3); margin: 0;">
                    @foreach(['received' => 'Received', 'pending' => 'Still owed', 'refunded' => 'Refunded', 'cash' => 'Cash recorded on site', 'gross' => 'All orders (incl. unpaid)', 'net' => 'Received, net of refunds'] as $key => $label)
                        <div>
                            <dt class="eb-text-label">{{ $label }}</dt>
                            <dd class="eb-text-price eb-m-0">{{ $sum[$key]['formatted'] }}</dd>
                        </div>
                    @endforeach
                </dl>
            @empty
                <x-empty-state icon="payment" title="No money recorded yet" description="Figures appear once you have orders." />
            @endforelse

            {{-- Settlement & payout transparency --}}
            <div style="margin-top: var(--space-4); padding-top: var(--space-3); border-top: 1px solid var(--color-border);">
                <div class="eb-cluster" style="justify-content: space-between; flex-wrap: wrap; gap: 0.5rem;">
                    <strong class="eb-text-label">Settlements &amp; payouts</strong>
                    <x-button variant="secondary" size="sm" :href="route('host.settlements')">Open settlements</x-button>
                </div>
                @forelse(($settlement_summary ?? []) as $sRow)
                    <p class="eb-help-text" style="margin: 0.4rem 0 0;">
                        {{ $sRow['currency'] }}:
                        pending {{ \App\Support\Money::formatMinor($sRow['pending_minor'], $sRow['currency']) }} ·
                        processing {{ \App\Support\Money::formatMinor($sRow['processing_minor'], $sRow['currency']) }} ·
                        paid out {{ \App\Support\Money::formatMinor($sRow['completed_minor'], $sRow['currency']) }}
                        @if($sRow['next_payout_at']) · next payout {{ $sRow['next_payout_at'] }}@endif
                    </p>
                @empty
                    <p class="eb-help-text" style="margin: 0.4rem 0 0;">No processor settlements yet — card and processor payments appear here with their fee breakdown once they succeed.</p>
                @endforelse
            </div>
        </section>

        {{-- Food preparation --}}
        <section id="forecast" class="eb-panel card eb-m-0">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Food to prepare</h2>
                    <p class="eb-card-subtitle card-subtitle">Portions on paid orders not yet handed over, plus your {{ $buffer_percent ?? 10 }}% buffer.</p>
                </div>
            </div>
            @if(collect($prep_items ?? [])->isEmpty())
                <x-empty-state icon="utensils" illustration="orders" title="No paid food orders yet" description="Menu items appear here as customers pay for food." />
            @else
                <div class="eb-table-wrap">
                    <table class="eb-table">
                        <caption class="sr-only">Food to prepare</caption>
                        <thead><tr><th scope="col">Item</th><th scope="col" class="eb-table-num">Sold</th><th scope="col" class="eb-table-num">Handed over</th><th scope="col" class="eb-table-num">Prepare</th></tr></thead>
                        <tbody>
                            @foreach($prep_items as $row)
                                @php
                                    $prepFulfilledPct = ($row['sold'] ?? 0) > 0 ? (int) round(($row['collected'] / $row['sold']) * 100) : 0;
                                @endphp
                                <tr>
                                    <td>
                                        <div class="eb-fw-7">{{ $row['item'] }}</div>
                                        <div class="eb-help-text">{{ $row['event'] }} · {{ $prepFulfilledPct }}% handed over</div>
                                    </td>
                                    <td class="eb-table-num">{{ $row['sold'] }}</td>
                                    <td class="eb-table-num">{{ $row['collected'] }}</td>
                                    <td class="eb-table-num" style="font-weight: 700; color: var(--color-accent);">{{ $row['prep_target'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    {{-- Staff --}}
    <section id="workers" class="eb-stack">
        <div class="eb-section-header">
            <div>
                <h2 class="eb-text-section-title eb-m-0">Staff ({{ $active_workers_count ?? 0 }} active)</h2>
                <p class="eb-text-supporting eb-m-0">Assign new staff from each event's Staff page. Revoking ends access immediately.</p>
            </div>
        </div>
        <x-data-table caption="Staff on your events" :columns="['Staff member', 'Event', 'Position', 'Station', 'Status', ['label' => 'Action', 'numeric' => true]]"
                      :empty="collect($workers ?? [])->isEmpty()" empty-title="No staff assigned yet" empty-text="Open an event's Staff page to add payment clerks, ticket checkers, food station workers or a supervisor.">
            @foreach($workers ?? [] as $worker)
                <tr>
                    <td>
                        <div class="eb-fw-6">{{ $worker->user->name ?? $worker->invite_email ?? 'Invited staff member' }}</div>
                        <div class="eb-help-text">{{ $worker->user->email ?? $worker->invite_email }}</div>
                    </td>
                    <td>{{ $eventTitles[$worker->event_id] ?? '—' }}</td>
                    <td>{{ $worker->worker_role->label() }}</td>
                    <td>{{ ($worker->station_assignment ?? 'all') === 'all' ? 'All stations' : ucfirst(str_replace('_', ' ', $worker->station_assignment)) }}</td>
                    <td>
                        @php
                            [$label, $class] = match (true) {
                                $worker->isRevoked() => ['Revoked', 'eb-badge-error'],
                                $worker->isExpired() => ['Expired', ''],
                                $worker->isScheduled() => ['Scheduled', 'eb-badge-info'],
                                $worker->isCurrentlyActive() => ['Active', 'eb-badge-success'],
                                default => [ucfirst(str_replace('_', ' ', (string) $worker->status)), 'eb-badge-warning'],
                            };
                        @endphp
                        <span class="eb-badge {{ $class }}">{{ $label }}</span>
                    </td>
                    <td class="eb-table-num">
                        @if(!$worker->isRevoked() && !$worker->isExpired())
                            <form method="POST" action="{{ route('host.events.staff.revoke', [$worker->event_id, $worker->id]) }}"
                                  data-confirm="Revoke this person's access now? They lose access immediately." data-confirm-destructive style="display: inline;">
                                @csrf
                                <input type="hidden" name="reason" value="Revoked from the host dashboard">
                                <button type="submit" class="eb-btn eb-btn-destructive eb-btn-sm">Revoke</button>
                            </form>
                        @else
                            <span class="eb-help-text">—</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-data-table>
    </section>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}" src="{{ asset('js/charts.js') }}" defer></script>
@endpush

<script nonce="{{ $cspNonce ?? '' }}">
    // Payment decisions go through the same validated service the API uses; the page reloads to show the result.
    document.querySelectorAll('[data-payment-decision]').forEach(function (button) {
        button.addEventListener('click', async function () {
            const status = button.dataset.paymentDecision;
            const number = button.dataset.number;
            let body = { status: status };
            if (status === 'rejected') {
                const reason = await window.EventBiteConfirm.ask({
                    title: 'Reject payment',
                    message: 'Why is the payment for ' + number + ' being rejected? The customer sees this reason.',
                    confirmText: 'Reject payment',
                    destructive: true,
                    input: { label: 'Reason for rejection', required: true, placeholder: 'e.g. Reference not found in our account' }
                });
                if (reason === null) return;
                if (!String(reason).trim()) { return; }
                body.rejection_reason = String(reason).trim();
            } else {
                const ok = await window.EventBiteConfirm.ask({
                    title: 'Verify payment',
                    message: 'Verify payment for ' + number + '? Only do this once the money is in your account.',
                    confirmText: 'Verify payment'
                });
                if (ok !== true) { return; }
            }
            const result = document.getElementById('review-result');
            button.disabled = true;
            try {
                const response = await fetch(@json(url('/api/v1/operations/orders')) + '/' + encodeURIComponent(button.dataset.order) + '/payment', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                    body: JSON.stringify(body),
                });
                const data = await response.json().catch(() => ({}));
                if (response.ok) { window.location.reload(); return; }
                result.hidden = false;
                result.textContent = data.message || data.error || 'The decision was not saved.';
                result.style.color = 'var(--color-error-text)';
            } catch (err) {
                result.hidden = false;
                result.textContent = 'Could not reach the server. Check your connection and try again.';
                result.style.color = 'var(--color-error-text)';
            } finally {
                button.disabled = false;
            }
        });
    });
</script>
@endsection
