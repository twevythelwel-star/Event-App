@extends('layouts.app')

@section('title', 'Widget — ' . $event->title)
@section('page-title', 'Embeddable widget')

@section('content')
<div class="eb-page-container eb-stack" style="max-width: 960px; gap: var(--layout-section-gap);">
    <x-page-header
        title="Embeddable widget"
        badge="Event host"
        :description="'Add ' . $event->title . ' to any website with one snippet.'"
        :breadcrumbs="[
            'Host dashboard' => route('host.dashboard'),
            $event->title => route('events.edit', $event->id),
            'Embeddable widget' => null,
        ]">
        <x-slot:actions>
            <a href="{{ route('events.edit', $event->id) }}" class="eb-btn eb-btn-secondary eb-btn-sm">&larr; Back to event</a>
            <a href="{{ $calendarUrl }}" class="eb-btn eb-btn-outline eb-btn-sm">
                <x-icon name="calendar" size="sm" />
                <span>Add to calendar (.ics)</span>
            </a>
        </x-slot:actions>
    </x-page-header>

    <form method="POST" action="{{ route('host.events.widget.save', $event->id) }}" class="eb-card eb-stack">
        @csrf
        <div class="eb-card-header" style="margin-bottom: 0;">
            <div>
                <h2 class="eb-card-title">Widget configuration</h2>
                <p class="eb-card-subtitle">Customize layout, size, theme, and visible event details.</p>
            </div>
        </div>

        <div class="eb-grid-2">
            <div class="eb-form-group" style="margin-bottom: 0;">
                <label for="widget-type" class="eb-label">Widget type</label>
                <select id="widget-type" name="type" class="eb-select">
                    @foreach($types as $t)
                        <option value="{{ $t }}" @selected(old('type', $widget?->type ?? 'event_card') === $t)>{{ str_replace('_', ' ', ucfirst($t)) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="eb-form-group" style="margin-bottom: 0;">
                <label for="widget-size" class="eb-label">Size</label>
                <select id="widget-size" name="size" class="eb-select">
                    @foreach(['small', 'medium', 'large'] as $s)
                        <option value="{{ $s }}" @selected(old('size', $widget?->config['size'] ?? 'medium') === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="eb-form-group" style="margin-bottom: 0;">
                <label for="widget-theme" class="eb-label">Theme</label>
                <select id="widget-theme" name="theme" class="eb-select">
                    @foreach(['dark', 'light', 'brand'] as $t)
                        <option value="{{ $t }}" @selected(old('theme', $widget?->config['theme'] ?? 'dark') === $t)>{{ ucfirst($t) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="eb-form-group" style="margin-bottom: 0;">
                <label for="widget-accent" class="eb-label">Accent colour</label>
                <input id="widget-accent" type="color" name="accent" value="{{ old('accent', $widget?->config['accent'] ?? '#7c3aed') }}" class="eb-input" style="width: 88px; height: 44px; padding: 4px; cursor: pointer;">
            </div>
        </div>

        <div class="eb-cluster" style="gap: var(--space-4);">
            @foreach(['show_price' => 'Show price', 'show_date' => 'Show date & time', 'show_venue' => 'Show venue'] as $key => $label)
                <label class="eb-choice-label">
                    <input type="hidden" name="{{ $key }}" value="0">
                    <input type="checkbox" name="{{ $key }}" value="1" @checked(old($key, $widget?->config[$key] ?? true)) class="eb-checkbox">
                    <span>{{ $label }}</span>
                </label>
            @endforeach
            <label class="eb-choice-label">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $widget?->is_active ?? true)) class="eb-checkbox">
                <span>Widget enabled</span>
            </label>
        </div>

        <div>
            <button type="submit" class="eb-btn eb-btn-primary">Save widget</button>
        </div>
    </form>

    <section class="eb-card eb-stack" aria-labelledby="widget-snippet-heading">
        <div class="eb-card-header" style="margin-bottom: 0;">
            <div>
                <h2 id="widget-snippet-heading" class="eb-card-title">Embed snippet</h2>
                <p class="eb-card-subtitle">Paste this where you want the widget to appear. It loads asynchronously and never slows your site down.</p>
            </div>
        </div>

        <label for="widget-snippet-code" class="sr-only">Embed snippet HTML</label>
        <textarea id="widget-snippet-code" readonly rows="6" class="eb-textarea" style="font-family: var(--font-mono); font-size: 0.8125rem;">{{ $snippet }}</textarea>

        <div class="eb-cluster">
            <a href="{{ $embedUrl }}" target="_blank" rel="noopener" class="eb-btn eb-btn-secondary eb-btn-sm">Preview widget</a>
            <span class="eb-text-supporting">Embed URL: <code class="eb-text-ticket-code" style="font-size: 0.8125rem;">{{ $embedUrl }}</code></span>
        </div>
    </section>

    <section class="eb-card eb-stack" aria-labelledby="widget-analytics-heading">
        <div class="eb-card-header" style="margin-bottom: 0;">
            <div>
                <h2 id="widget-analytics-heading" class="eb-card-title">Widget analytics</h2>
                <p class="eb-card-subtitle">Last {{ $analytics['days'] }} days</p>
            </div>
        </div>

        <div class="eb-grid-3">
            <div class="eb-metric-card">
                <span class="eb-metric-label">Impressions</span>
                <span class="eb-metric-value">{{ number_format($analytics['impressions']) }}</span>
            </div>
            <div class="eb-metric-card">
                <span class="eb-metric-label">Clicks</span>
                <span class="eb-metric-value">{{ number_format($analytics['clicks']) }}</span>
            </div>
            <div class="eb-metric-card">
                <span class="eb-metric-label">Calendar adds</span>
                <span class="eb-metric-value">{{ number_format($analytics['calendar_adds']) }}</span>
            </div>
        </div>

        @if(count($analytics['by_day']))
            <div class="eb-table-wrap">
                <table class="eb-table">
                    <thead>
                        <tr>
                            <th scope="col">Day</th>
                            <th scope="col" class="eb-table-num">Impressions</th>
                            <th scope="col" class="eb-table-num">Clicks</th>
                            <th scope="col" class="eb-table-num">Calendar adds</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_reverse($analytics['by_day']) as $row)
                            <tr>
                                <td>{{ $row['day'] }}</td>
                                <td class="eb-table-num">{{ $row['impressions'] }}</td>
                                <td class="eb-table-num">{{ $row['clicks'] }}</td>
                                <td class="eb-table-num">{{ $row['calendar_adds'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="eb-text-supporting" style="margin: 0;">No widget activity yet.</p>
        @endif
    </section>

    <section class="eb-card eb-stack" aria-labelledby="widget-how-it-works-heading">
        <h2 id="widget-how-it-works-heading" class="eb-card-title">How it works</h2>
        <ul class="eb-text-body" style="margin: 0; padding-left: 1.25rem; display: grid; gap: var(--space-2);">
            <li><strong>Event card</strong> — a compact card with artwork, date, venue and a "View event" button.</li>
            <li><strong>Ticket button</strong> — a single call-to-action button linking to your event page.</li>
            <li><strong>Banner</strong> — a slim one-line strip for sidebars and footers.</li>
            <li>The widget only renders while the event is published and public; unpublishing removes it everywhere automatically.</li>
            <li>Clicks and impressions are counted anonymously — no personal data is collected.</li>
        </ul>
    </section>
</div>
@endsection
