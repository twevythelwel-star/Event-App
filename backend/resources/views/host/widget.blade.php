@extends('layouts.app')
@section('title', 'Widget — ' . $event->title)
@section('content')
<div class="max-w-4xl mx-auto px-4 py-8 space-y-8">
    <div class="flex items-center justify-between flex-wrap gap-3">
        <div>
            <a href="{{ route('events.edit', $event->id) }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; Back to event</a>
            <h1 class="text-2xl font-bold text-gray-900">Embeddable widget</h1>
            <p class="text-sm text-gray-500 mt-1">Add {{ $event->title }} to any website with one snippet.</p>
        </div>
        <a href="{{ $calendarUrl }}" class="text-sm font-semibold text-indigo-600 hover:underline">Add to calendar (.ics)</a>
    </div>

    <form method="POST" action="{{ route('host.events.widget.save', $event->id) }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-5">
        @csrf
        <div class="grid sm:grid-cols-2 gap-4">
            <label class="block">
                <span class="text-sm font-medium text-gray-700">Widget type</span>
                <select name="type" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    @foreach($types as $t)
                        <option value="{{ $t }}" @selected(old('type', $widget?->type ?? 'event_card') === $t)>{{ str_replace('_', ' ', ucfirst($t)) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">Size</span>
                <select name="size" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    @foreach(['small','medium','large'] as $s)
                        <option value="{{ $s }}" @selected(old('size', $widget?->config['size'] ?? 'medium') === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">Theme</span>
                <select name="theme" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    @foreach(['dark','light','brand'] as $t)
                        <option value="{{ $t }}" @selected(old('theme', $widget?->config['theme'] ?? 'dark') === $t)>{{ ucfirst($t) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">Accent colour</span>
                <input type="color" name="accent" value="{{ old('accent', $widget?->config['accent'] ?? '#7c3aed') }}" class="mt-1 h-9 w-16 rounded border-gray-300">
            </label>
        </div>
        <div class="flex flex-wrap gap-6 text-sm text-gray-700">
            @foreach(['show_price' => 'Show price', 'show_date' => 'Show date & time', 'show_venue' => 'Show venue'] as $key => $label)
                <label class="inline-flex items-center gap-2">
                    <input type="hidden" name="{{ $key }}" value="0">
                    <input type="checkbox" name="{{ $key }}" value="1" @checked(old($key, $widget?->config[$key] ?? true)) class="rounded border-gray-300 text-indigo-600">
                    {{ $label }}
                </label>
            @endforeach
            <label class="inline-flex items-center gap-2">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $widget?->is_active ?? true)) class="rounded border-gray-300 text-indigo-600">
                Widget enabled
            </label>
        </div>
        <button class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700">Save widget</button>
    </form>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3">
        <h2 class="font-semibold text-gray-900">Embed snippet</h2>
        <p class="text-sm text-gray-500">Paste this where you want the widget to appear. It loads asynchronously and never slows your site down.</p>
        <textarea readonly rows="6" class="w-full rounded-lg border-gray-300 font-mono text-xs bg-gray-50 p-3">{{ $snippet }}</textarea>
        <div class="flex items-center gap-4 text-sm">
            <a href="{{ $embedUrl }}" target="_blank" rel="noopener" class="text-indigo-600 hover:underline font-medium">Preview widget</a>
            <span class="text-gray-400">·</span>
            <span class="text-gray-500">Embed URL: <code class="text-xs">{{ $embedUrl }}</code></span>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
        <h2 class="font-semibold text-gray-900">Widget analytics <span class="text-sm font-normal text-gray-400">(last {{ $analytics['days'] }} days)</span></h2>
        <div class="grid grid-cols-3 gap-4 text-center">
            <div class="rounded-lg bg-gray-50 p-4"><div class="text-2xl font-bold">{{ number_format($analytics['impressions']) }}</div><div class="text-xs text-gray-500">Impressions</div></div>
            <div class="rounded-lg bg-gray-50 p-4"><div class="text-2xl font-bold">{{ number_format($analytics['clicks']) }}</div><div class="text-xs text-gray-500">Clicks</div></div>
            <div class="rounded-lg bg-gray-50 p-4"><div class="text-2xl font-bold">{{ number_format($analytics['calendar_adds']) }}</div><div class="text-xs text-gray-500">Calendar adds</div></div>
        </div>
        @if(count($analytics['by_day']))
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs text-gray-500 border-b"><th class="py-2">Day</th><th>Impressions</th><th>Clicks</th><th>Calendar adds</th></tr></thead>
                    <tbody>
                        @foreach(array_reverse($analytics['by_day']) as $row)
                            <tr class="border-b border-gray-100"><td class="py-1.5">{{ $row['day'] }}</td><td>{{ $row['impressions'] }}</td><td>{{ $row['clicks'] }}</td><td>{{ $row['calendar_adds'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-gray-400">No widget activity yet.</p>
        @endif
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-2 text-sm text-gray-600">
        <h2 class="font-semibold text-gray-900">How it works</h2>
        <ul class="list-disc pl-5 space-y-1">
            <li><strong>Event card</strong> — a compact card with artwork, date, venue and a "View event" button.</li>
            <li><strong>Ticket button</strong> — a single call-to-action button linking to your event page.</li>
            <li><strong>Banner</strong> — a slim one-line strip for sidebars and footers.</li>
            <li>The widget only renders while the event is published and public; unpublishing removes it everywhere automatically.</li>
            <li>Clicks and impressions are counted anonymously — no personal data is collected.</li>
        </ul>
    </div>
</div>
@endsection
