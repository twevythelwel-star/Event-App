EventBite

{{ $log->message }}
@if(!empty($receiptText))

----------------------------------------
{{ $receiptText }}
@endif
@if(!empty($unsubscribeUrl))

Turn off promotional emails and texts: {{ $unsubscribeUrl }}
Order receipts and purchase updates will continue.
@endif
