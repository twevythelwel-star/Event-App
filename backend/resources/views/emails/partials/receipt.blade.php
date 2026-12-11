{{-- Itemized receipt for emails (inline styles for mail clients). $r comes from ReceiptService::forOrder(). --}}
@php
    $cell = 'padding:6px 0;border-bottom:1px solid #eef1f5;vertical-align:top;';
    $num = $cell . 'text-align:right;white-space:nowrap;';
@endphp
<div class="iu-margin-top-24px iu-padding-top-16px iu-border-top-2px-solid-e4e9ef iu-font-size-14px iu-line-height-1-5">
    <h2 class="iu-margin-0-0-4px iu-font-size-17px">Receipt · Order {{ $r['order_reference'] }}</h2>
    <p class="iu-margin-0-0-12px iu-color-4b5a6e">
        <strong class="iu-color-142033">{{ $r['event_name'] }}</strong><br>
        @if($r['event_date']){{ $r['event_date'] }}@endif @if($r['event_time'])· {{ $r['event_time'] }}@endif<br>
        @if($r['venue']){{ $r['venue'] }}@endif
    </p>

    <table class="iu-width-100 iu-border-collapse-collapse iu-font-size-14px" role="presentation">
        @foreach(['tickets' => 'Tickets', 'food' => 'Food'] as $key => $heading)
            @if($r[$key])
                <tr><td class="iu-padding-10px-0-4px iu-font-weight-bold" colspan="3">{{ $heading }}</td></tr>
                @foreach($r[$key] as $line)
                    <tr>
                        <td style="{{ $cell }}">{{ $line['name'] }}@if($line['details'])<br><span class="iu-color-6b7a8f iu-font-size-12px">{{ $line['details'] }}</span>@endif</td>
                        <td style="{{ $num }}color:#4b5a6e;">{{ $line['quantity'] }} × {{ $line['unit_price'] }}</td>
                        <td style="{{ $num }}">{{ $line['line_total'] }}</td>
                    </tr>
                @endforeach
            @endif
        @endforeach
        <tr><td class="iu-padding-10px-0-4px" colspan="2">Subtotal</td><td class="iu-padding-10px-0-4px iu-text-align-right">{{ $r['subtotal'] }}</td></tr>
        @foreach($r['charges'] as $charge)
            <tr><td class="iu-padding-2px-0 iu-color-4b5a6e" colspan="2">{{ $charge['label'] }}</td><td class="iu-padding-2px-0 iu-text-align-right iu-color-4b5a6e">{{ $charge['amount'] }}</td></tr>
        @endforeach
        <tr><td class="iu-padding-8px-0 iu-font-weight-bold iu-border-top-1px-solid-d8dee7" colspan="2">Total ({{ $r['currency'] }})</td><td class="iu-padding-8px-0 iu-text-align-right iu-font-weight-bold iu-border-top-1px-solid-d8dee7">{{ $r['total'] }}</td></tr>
        <tr><td class="iu-padding-2px-0" colspan="2">Paid</td><td class="iu-padding-2px-0 iu-text-align-right">{{ $r['amount_paid'] }}</td></tr>
        @if($r['refunded'])<tr><td class="iu-padding-2px-0" colspan="2">Refunded</td><td class="iu-padding-2px-0 iu-text-align-right">{{ $r['refunded'] }}</td></tr>@endif
        @if($r['balance_due'])<tr><td class="iu-padding-2px-0 iu-font-weight-bold" colspan="2">Balance due</td><td class="iu-padding-2px-0 iu-text-align-right iu-font-weight-bold">{{ $r['balance_due'] }}</td></tr>@endif
    </table>

    <p class="iu-margin-12px-0-0 iu-color-4b5a6e">
        Payment: <strong class="iu-color-142033">{{ $r['payment_status'] }}</strong> · {{ $r['payment_method'] }}
        @if($r['payment_reference'])<br>Your payment reference: {{ $r['payment_reference'] }}@endif
        @if($r['verified_at'])<br>Confirmed {{ $r['verified_at'] }}@endif
        @if($r['placed_at'])<br>Ordered {{ $r['placed_at'] }}@endif
        <br>Ticket code: {{ $r['ticket_code'] }}
    </p>
    @unless($r['payment_settled'])
        <p class="iu-margin-8px-0-0 iu-color-8a5a00">This is not proof of payment. Your ticket becomes valid once the payment is confirmed.</p>
    @endunless
    <p class="iu-margin-12px-0-0"><a class="iu-color-1d4ed8" href="{{ $r['ticket_url'] }}">View your ticket and order</a></p>
</div>
