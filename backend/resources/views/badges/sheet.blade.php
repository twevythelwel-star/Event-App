<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Name badges — {{ $event->title }}</title>
<style>
    body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 16px; }
    .toolbar { margin-bottom: 16px; display: flex; gap: 12px; align-items: center; }
    .sheet { display: grid; grid-template-columns: repeat(2, 3.5in); gap: 0.15in; }
    .badge { width: 3.5in; height: 2.25in; border: 1px dashed #999; box-sizing: border-box; padding: 0.15in; display: flex; gap: 0.12in; page-break-inside: avoid; break-inside: avoid; }
    .badge .info { flex: 1; display: flex; flex-direction: column; justify-content: space-between; min-width: 0; }
    .badge .event { font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: #555; }
    .badge .name { font-size: 24px; font-weight: 800; line-height: 1.1; word-wrap: break-word; }
    .badge .tier { font-size: 12px; font-weight: 700; background: #111; color: #fff; padding: 3px 8px; border-radius: 3px; align-self: flex-start; }
    .badge .qr svg { width: 1.1in; height: 1.1in; }
    .muted { color: #666; font-size: 12px; }
    @media print { .toolbar { display: none; } body { margin: 0.25in; } .badge { border-color: #ddd; } }
</style>
</head>
<body>
    <div class="toolbar">
        <strong>{{ $event->title }}</strong>
        <span class="muted">{{ count($badges) }} badge(s) · 3.5 × 2.25 in · print at 100%</span>
        <button type="button" data-csp-click="print">Print</button>
    </div>
    @if($badges === [])
        <p class="muted">No paid tickets to print badges for yet.</p>
    @endif
    <div class="sheet">
        @foreach($badges as $badge)
            <div class="badge">
                <div class="info">
                    <div class="event">{{ $event->title }}</div>
                    <div class="name">{{ $badge['name'] }}</div>
                    <div class="tier">{{ $badge['tier'] }}</div>
                </div>
                <div class="qr">{!! $badge['qr'] !!}</div>
            </div>
        @endforeach
    </div>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.querySelectorAll('[data-csp-click="print"]').forEach(function (button) {
            button.addEventListener('click', function () { window.print(); });
        });
        @if($autoPrint ?? false)
            window.addEventListener('load', function () { window.print(); });
        @endif
    </script>
</body>
</html>
