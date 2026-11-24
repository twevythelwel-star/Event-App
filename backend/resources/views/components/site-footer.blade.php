{{--
    Site-wide footer: brand identity, primary navigation, legal links and copyright.
    Used by layouts/app and layouts/admin so branding is consistent everywhere.
--}}
@php
    $year = now()->year;
@endphp
<footer class="eb-site-footer">
    <div class="eb-site-footer-inner">
        <div class="eb-site-footer-brand">
            <x-brand-logo variant="compact" alt="EventBite" />
            <p class="eb-site-footer-tagline">Events, tickets &amp; food — discover, book and enjoy.</p>
        </div>
        <nav class="eb-site-footer-col" aria-label="Explore">
            <h2 class="eb-site-footer-heading">Explore</h2>
            <a href="{{ route('events.index') }}">Browse events</a>
            <a href="{{ route('explore.index') }}">Explore cities</a>
            <a href="{{ route('food.experience') }}">Food experiences</a>
        </nav>
        <nav class="eb-site-footer-col" aria-label="EventBite">
            <h2 class="eb-site-footer-heading">EventBite</h2>
            <a href="{{ route('pages.about') }}">About</a>
            <a href="{{ route('pages.contact') }}">Contact</a>
            <a href="{{ route('pages.pricing') }}">Pricing</a>
            <a href="{{ route('pages.services') }}">Services</a>
            <a href="{{ route('pages.blog') }}">Blog</a>
            <a href="{{ route('host.apply') }}">Host an event</a>
        </nav>
        <nav class="eb-site-footer-col" aria-label="Legal">
            <h2 class="eb-site-footer-heading">Legal</h2>
            @foreach(\App\Support\LegalPages::PAGES as $legalSlug => $legalPage)
                <a href="{{ $legalSlug === 'jurisdictions' ? route('legal.jurisdictions') : route('legal.show', $legalSlug) }}">{{ $legalPage['title'] }}</a>
            @endforeach
        </nav>
    </div>
    <div class="eb-site-footer-bottom">
        <span>&copy; {{ $year }} EventBite. All rights reserved.</span>
        <span>General information, not legal advice.</span>
    </div>
</footer>
