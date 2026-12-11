<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Table cards — {{ $event->title }}</title>
<style>
    body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 16px; }
    .toolbar { margin-bottom: 16px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
    .sheet { display: grid; grid-template-columns: repeat(2, 4in); gap: 0.2in; }
    .card { width: 4in; height: 5in; border: 1px dashed #999; box-sizing: border-box; padding: 0.3in; text-align: center;
            display: flex; flex-direction: column; align-items: center; justify-content: space-between; page-break-inside: avoid; break-inside: avoid; }
    .card .event { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; color: #555; }
    .card .table { font-size: 44px; font-weight: 800; }
    .card .cta { font-size: 18px; font-weight: 700; }
    .card .qr svg { width: 2in; height: 2in; }
    .muted { color: #666; font-size: 12px; }
    @media print { .toolbar { display: none; } body { margin: 0.25in; } .card { border-color: #ddd; } }
</style>
</head>
<body>
    <form class="toolbar" method="GET">
        <strong>{{ $event->title }}</strong>
        <label>Tables <input class="iu-width-4em" type="number" name="from" min="1" max="999" value="{{ $from }}"></label>
        <label>to <input class="iu-width-4em" type="number" name="to" min="1" max="999" value="{{ $to }}"></label>
        <button type="submit">Update</button>
        <button type="button" data-csp-click="print">Print</button>
        <span class="muted">Up to 100 cards at a time · 4 × 5 in · print at 100%</span>
    </form>
    <div class="sheet">
        @foreach($cards as $card)
            <div class="card">
                <div class="event">{{ $event->title }}</div>
                <div class="table">Table {{ $card['table'] }}</div>
                <div class="qr">{!! $card['qr'] !!}</div>
                <div>
                    <div class="cta">Scan to order food</div>
                    <div class="muted">Pay with Apple Pay or Google Pay · ticket holders</div>
                </div>
            </div>
        @endforeach
    </div>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.querySelectorAll('[data-csp-click="print"]').forEach(function (button) {
            button.addEventListener('click', function () { window.print(); });
        });
    </script>
</body>
</html>
