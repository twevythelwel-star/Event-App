<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>EventBite Live Report — {{ $event->title }}</title>
<style>
    body { font-family: Arial, sans-serif; color: #111; margin: 32px; font-size: 13px; }
    h1 { font-size: 20px; margin-bottom: 4px; }
    h2 { font-size: 15px; margin-top: 24px; border-bottom: 1px solid #ccc; padding-bottom: 4px; }
    .meta { color: #555; margin-bottom: 16px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th, td { border: 1px solid #ddd; padding: 5px 8px; text-align: left; }
    th { background: #f3f4f6; }
    .grid { display: flex; gap: 24px; flex-wrap: wrap; }
    .stat { min-width: 140px; }
    .stat .num { font-size: 22px; font-weight: bold; }
    .muted { color: #666; font-size: 11px; }
    @media print { body { margin: 12mm; } }
</style>
</head>
<body>
    <h1>{{ $event->title }}</h1>
    <div class="meta">
        Event ID: {{ $event->id }} · Generated {{ $generatedAt->format('Y-m-d H:i:s') }} ·
        Status: {{ $event->status }}
        @if($event->starts_at) · Starts {{ $event->starts_at->format('Y-m-d H:i') }} @endif
        @if($event->ends_at) · Ends {{ $event->ends_at->format('Y-m-d H:i') }} @endif
    </div>

    <h2>Admissions</h2>
    <div class="grid">
        <div class="stat"><div class="num">{{ $snapshot['admission']['guests_admitted'] ?? 0 }}</div><div class="muted">Guests admitted</div></div>
        <div class="stat"><div class="num">{{ $snapshot['admission']['orders_scanned'] ?? 0 }}</div><div class="muted">Orders scanned</div></div>
        <div class="stat"><div class="num">{{ $snapshot['admission']['scans_last_hour'] ?? 0 }}</div><div class="muted">Scans last hour</div></div>
        <div class="stat"><div class="num">{{ ($snapshot['capacity']['admitted'] ?? 0) }}/{{ $snapshot['capacity']['capacity'] ?? '∞' }}</div><div class="muted">Capacity ({{ $snapshot['capacity']['percent'] ?? '—' }}%)</div></div>
    </div>

    <h2>Sales</h2>
    <table>
        <thead><tr><th>Currency</th><th>Orders</th><th>Gross (minor)</th><th>Collected (minor)</th></tr></thead>
        <tbody>
        @forelse(($snapshot['sales']['revenue_by_currency'] ?? []) as $rev)
            <tr><td>{{ $rev['currency'] }}</td><td>{{ $rev['orders'] }}</td><td>{{ $rev['gross_minor'] }}</td><td>{{ $rev['collected_minor'] }}</td></tr>
        @empty
            <tr><td colspan="4">No settled sales yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    <p class="muted">Orders by status: @foreach(($snapshot['sales']['by_status'] ?? []) as $status => $count){{ $status }}: {{ $count }}{{ !$loop->last ? ' · ' : '' }}@endforeach</p>

    <h2>Food fulfillment</h2>
    <p>
        Ordered portions: {{ $snapshot['food_board']['total_portions'] ?? 0 }} ·
        Collected: {{ $snapshot['food_board']['collected_portions'] ?? 0 }} ·
        Remaining: {{ $snapshot['food_board']['remaining_portions'] ?? 0 }}
    </p>
    @if(!empty($snapshot['food_board']['items']))
    <table>
        <thead><tr><th>Item</th><th>Vendor</th><th>Ordered</th><th>Collected</th><th>Remaining</th><th>Rate</th></tr></thead>
        <tbody>
        @foreach(array_slice($snapshot['food_board']['items'], 0, 30) as $item)
            <tr><td>{{ $item['name'] }}</td><td>{{ $item['vendor'] ?? '—' }}</td><td>{{ $item['ordered'] }}</td><td>{{ $item['collected'] }}</td><td>{{ $item['remaining'] }}</td><td>{{ $item['fulfillment_rate'] }}%</td></tr>
        @endforeach
        </tbody>
    </table>
    @endif

    <h2>Analytics</h2>
    <p class="muted">
        Food forecast — ordered: {{ $analytics['food_forecast']['ordered_portions'] ?? 0 }},
        collected: {{ $analytics['food_forecast']['collected_portions'] ?? 0 }},
        projected: {{ $analytics['food_forecast']['projected_portions'] ?? 0 }},
        prep target ({{ $analytics['food_forecast']['buffer_percent'] ?? 10 }}% buffer): {{ $analytics['food_forecast']['prep_target_with_buffer'] ?? 0 }}.
    </p>
    <p class="muted">
        Peak order hours: @foreach(($analytics['peak_hours']['peak_order_hours'] ?? []) as $h){{ str_pad($h['hour'], 2, '0', STR_PAD_LEFT) }}:00 ({{ $h['orders'] }}){{ !$loop->last ? ', ' : '' }}@endforeach
    </p>

    <h2>Open alerts</h2>
    @if(!empty($snapshot['alerts']))
    <ul>
        @foreach($snapshot['alerts'] as $alert)
            <li><strong>{{ strtoupper($alert['severity']) }}</strong> — {{ $alert['message'] }}</li>
        @endforeach
    </ul>
    @else
    <p class="muted">No open alerts.</p>
    @endif

    <script nonce="{{ $cspNonce ?? '' }}">window.onload = function () { window.print(); };</script>
</body>
</html>
