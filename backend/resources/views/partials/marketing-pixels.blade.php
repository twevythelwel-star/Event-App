{{-- Marketing pixels. Each snippet renders only when its ID is configured in
     services.marketing (FACEBOOK_PIXEL_ID / GOOGLE_ANALYTICS_ID). Nonces satisfy CSP;
     scripts they load are covered by 'strict-dynamic'. --}}
@php
    $fbPixelId = config('services.marketing.facebook_pixel_id');
    $gaId = config('services.marketing.google_analytics_id');
@endphp
@if($fbPixelId)
    <script nonce="{{ $cspNonce }}">
        !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
        n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
        n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
        t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}
        (window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');
        fbq('init', @json($fbPixelId));
        fbq('track', 'PageView');
    </script>
    <noscript><img class="iu-display-none" height="1" width="1" src="https://www.facebook.com/tr?id={{ $fbPixelId }}&ev=PageView&noscript=1" alt=""></noscript>
@endif
@if($gaId)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $gaId }}" nonce="{{ $cspNonce }}"></script>
    <script nonce="{{ $cspNonce }}">
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        gtag('config', @json($gaId));
    </script>
@endif
