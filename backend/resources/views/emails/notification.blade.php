<!doctype html>
<html lang="en">
<body class="iu-margin-0 iu-padding-24px iu-background-f4f6f8 iu-font-family-arial-sans-serif iu-color-142033">
    <div class="iu-max-width-600px iu-margin-0-auto iu-padding-24px iu-background-ffffff iu-border-1px-solid-e4e9ef iu-border-radius-12px">
        {{-- The logo on its own brand band: a PNG (every mail client shows PNG), on the brand background. --}}
        <div class="iu-margin-24px-24px-24px iu-padding-20px-24px iu-background-07111f iu-border-radius-12px-12px-0-0">
            <x-brand-logo class="iu-display-block iu-width-180px iu-max-width-100 iu-height-auto" variant="email" />
        </div>
        <div class="iu-font-size-15px iu-line-height-1-6 iu-white-space-pre-line">{{ $log->message }}</div>

        @if(!empty($receipt))
            @include('emails.partials.receipt', ['r' => $receipt])
        @endif
        @if(!empty($unsubscribeUrl))
            <p class="iu-font-size-12px iu-color-5d6878">Promotional message? <a href="{{ $unsubscribeUrl }}">Unsubscribe from promotional emails and texts</a>.</p>
        @endif
    </div>
</body>
</html>
