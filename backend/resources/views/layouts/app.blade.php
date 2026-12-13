<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- theme-color is a UA hint outside the CSS cascade: var() does not resolve there, so pin the
         brand navy for dark and the light canvas for light via media queries. --}}
    <meta name="theme-color" content="#07111F" media="(prefers-color-scheme: dark)">
    <meta name="theme-color" content="#F4F6FA" media="(prefers-color-scheme: light)">
    <script nonce="{{ $cspNonce ?? '' }}">
        /* Theme bootstrap: resolve the stored preference before first paint so
           the wrong theme never flashes. js/theme-toggle.js takes over after. */
        (function () {
            var pref = 'system';
            try { pref = window.localStorage.getItem('eventbite-theme') || 'system'; } catch (e) {}
            if (pref !== 'light' && pref !== 'dark') { pref = 'system'; }
            var resolved = pref === 'system'
                ? (window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark')
                : pref;
            var root = document.documentElement;
            root.setAttribute('data-theme', resolved);
            root.setAttribute('data-theme-pref', pref);
            root.style.colorScheme = resolved;
        })();
    </script>
    @php
        // One description feeds the meta tag and both social tags; pages override via
        // @section('meta-description'). yieldContent is safe here: child sections are
        // registered before the layout renders.
        $metaDescription = trim((string) $__env->yieldContent('meta-description'));
        $metaDescription = $metaDescription !== '' ? $metaDescription : \App\Services\Seo\MetaDescriptionService::forHomepage();
        $metaRobots = trim((string) $__env->yieldContent('robots'));
        $metaRobots = $metaRobots !== '' ? $metaRobots : \App\Services\Seo\RobotsMeta::default(request());
    @endphp
    <meta name="description" content="{{ $metaDescription }}">
    <meta name="robots" content="{{ $metaRobots }}">
    <meta property="og:site_name" content="EventBite">
    <meta property="og:title" content="@yield('title', 'EventBite — Events, Tickets & Food')">
    <meta property="og:image" content="{{ asset('images/branding/backgrounds/eventbite-og-1200x630.webp') }}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="EventBite — Events, Food & Culture">
    <meta property="og:locale" content="en_US">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:site" content="@eventbite">
    <meta name="twitter:creator" content="@eventbite">
    <meta name="twitter:title" content="@yield('title', 'EventBite — Events, Tickets & Food')">
    <meta name="twitter:description" content="{{ $metaDescription }}">
    <meta name="twitter:image" content="{{ asset('images/branding/backgrounds/eventbite-og-1200x630.webp') }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/eventbite-app-32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('icons/eventbite-app-16.png') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('icons/eventbite-app-192.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/eventbite-app-180.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <title>@yield('title', 'EventBite — Events, Tickets & Food')</title>

    {{-- Critical CSS: the above-the-fold shell styles are inlined so first paint
         is styled before any external stylesheet arrives. The file is served
         from public/css/critical.css (keep it in sync with the bundle modules). --}}
    <style>{!! file_get_contents(public_path('css/critical.css')) !!}</style>

    {{-- CSP-safe delegated handlers (including stylesheet.swap and img.fallback) must
         register before deferred print-swap stylesheets are parsed. --}}
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/csp-actions.js')"></script>

    {{-- Modern Sans-Serif Typography with System Fallbacks. The stylesheet is
         non-render-blocking (media=print swap); display=swap keeps text visible
         in the fallback face until the webfonts land. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preload" as="style" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" media="print" data-csp-load="stylesheet.swap">
    <noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet"></noscript>

    {{-- Modular EventBite Design System: one concatenated, minified, versioned bundle.
         Non-critical below the fold, so it loads without blocking first paint;
         the inlined critical CSS covers the shell until it arrives. --}}
    <link rel="preload" as="style" href="@vasset('css/bundle-app.min.css')">
    <link rel="stylesheet" href="@vasset('css/bundle-app.min.css')" media="print" data-csp-load="stylesheet.swap">
    <noscript><link rel="stylesheet" href="@vasset('css/bundle-app.min.css')"></noscript>
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/theme-toggle.js')" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/animations.js')" defer></script>
    {{-- Performance monitor config (budgets + sampling) consumed by js/performance-monitor.js --}}
    @php
        $perfConfig = [
            'enabled' => (bool) config('performance.monitoring.enabled', true),
            'sampleRate' => (float) config('performance.monitoring.sample_rate', 0.1),
            'endpoint' => config('performance.monitoring.endpoint', '/performance/vitals'),
            'debugParams' => config('performance.monitoring.debug_params', ['perf_debug']),
            'budgets' => config('performance.budgets', []),
        ];
    @endphp
    <script nonce="{{ $cspNonce ?? '' }}">window.__eventBitePerf = {!! json_encode($perfConfig, JSON_UNESCAPED_SLASHES) !!};</script>

    {{-- App chrome styles live in public/css/07-page-specific.css. --}}

    {{-- Page-specific head tags, such as a preload for the page's main (LCP) image --}}
    @stack('head')

    {{-- Canonical URL: the page's own, or else the current URL; never both --}}
    @hasstack('canonical')
        @stack('canonical')
    @else
        <x-canonical />
    @endif

    {{-- Marketing pixels: rendered only on public (non-authenticated) pages and only when configured --}}
    @guest
        @include('partials.marketing-pixels')
    @endguest
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to main content</a>

    {{-- Branded splash: shows once per browser session while the shell loads, then fades out. --}}
    <div id="ebSplash" class="eb-splash" role="status" aria-label="Loading EventBite">
        <x-brand-logo variant="loading" alt="EventBite" loading="eager" />
        <span class="eb-splash-bar" aria-hidden="true"><span></span></span>
    </div>
    <noscript><style>.eb-splash{display:none}</style></noscript>
    <script nonce="{{ $cspNonce ?? '' }}">
        (function () {
            var splash = document.getElementById('ebSplash');
            if (!splash) { return; }
            try {
                if (sessionStorage.getItem('ebSplashShown')) { splash.remove(); return; }
                sessionStorage.setItem('ebSplashShown', '1');
            } catch (e) { /* storage unavailable: show once anyway */ }
            var hide = function () {
                splash.classList.add('eb-splash--hide');
                setTimeout(function () { splash.remove(); }, 450);
            };
            if (document.readyState === 'complete') { hide(); }
            else { window.addEventListener('load', hide, { once: true }); }
            // Never trap the user behind the splash.
            setTimeout(hide, 4000);
        })();
    </script>

    <div class="eb-app-shell app-shell">
        <!-- Mobile Drawer Backdrop -->
        <div class="mobile-drawer-backdrop" id="drawerBackdrop" aria-hidden="true" data-csp-click="toggleMobileMenu"></div>

        <!-- Management & Platform Sidebar -->
        <aside class="eb-management-sidebar app-sidebar eb-app-sidebar" id="appSidebar" aria-label="Main navigation">
            <a href="{{ route('home') }}" class="eb-sidebar-brand sidebar-brand">
                <div class="brand-text-wrap eb-brand-text-wrap">
                    <x-brand-logo variant="compact" loading="eager" />
                    <span class="brand-subtitle eb-brand-subtitle">Events, tickets &amp; food</span>
                </div>
            </a>

            @hasSection('navigation')
                <div class="eb-sidebar-nav sidebar-nav" role="navigation" aria-label="Section navigation">
                    @yield('navigation')
                </div>
            @else
                <x-management-sidebar :user="Auth::user()" />
            @endif

            @auth
                <div class="eb-sidebar-footer sidebar-footer">
                    <div class="user-profile-preview eb-user-profile-preview">
                        <div class="user-avatar eb-user-avatar" aria-hidden="true">
                            {{ strtoupper(substr(Auth::user()->first_name ?? Auth::user()->name ?? 'U', 0, 1)) }}{{ strtoupper(substr(Auth::user()->last_name ?? '', 0, 1)) }}
                        </div>
                        <div class="user-info-text eb-user-info-text">
                            <span class="user-display-name eb-user-display-name">{{ Auth::user()->name }}</span>
                            <span class="user-role-badge-text eb-user-role-badge-text">{{ Auth::user()->getActiveRole()->label() }}</span>
                        </div>
                    </div>

                    <form class="eb-m-0" action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button type="submit" class="eb-btn eb-btn-icon" title="Sign Out" aria-label="Sign Out">
                            <x-icon name="logout" size="sm" />
                        </button>
                    </form>
                </div>
            @else
                <div class="eb-sidebar-footer sidebar-footer eb-sidebar-footer-auth iu-flex-direction-column iu-align-items-stretch">
                    <div class="eb-text-label iu-display-flex iu-align-items-center iu-gap-0-5rem">
                        <x-icon name="tickets" size="sm" />
                        <span>Join EventBite</span>
                    </div>
                    <div class="iu-display-flex iu-gap-0-5rem">
                        <a href="{{ route('login') }}" class="eb-btn eb-btn-secondary eb-btn-sm iu-flex-1" id="sidebarFooterLoginBtn">Sign In</a>
                        <a href="{{ route('register') }}" class="eb-btn eb-btn-primary eb-btn-sm iu-flex-1" id="sidebarFooterRegisterBtn">Sign Up</a>
                    </div>
                </div>
            @endauth
        </aside>

        <!-- Main Content Canvas -->
        <div class="eb-app-main app-main">
            <!-- Top Header -->
            <header class="eb-app-header app-header">
                <div class="header-left">
                    <x-brand-logo variant="mobile" :link="true" href="{{ route('home') }}" class="header-mobile-logo" alt="EventBite home" loading="eager" />
                    <button type="button" class="mobile-menu-toggle" id="mobileMenuToggle" data-csp-click="toggleMobileMenu" aria-label="Toggle Navigation Drawer" aria-expanded="false" aria-controls="appSidebar">
                        <x-icon name="menu-bars" size="md" />
                    </button>
                    <nav class="breadcrumb-wrap" aria-label="Breadcrumb">
                        <a class="breadcrumb-item" href="{{ route('home') }}">EventBite</a>
                        <span class="breadcrumb-separator" aria-hidden="true">&rsaquo;</span>
                        <span class="breadcrumb-current" aria-current="page">@yield('page-title', 'Dashboard')</span>
                    </nav>
                </div>

                <div class="header-actions">
                    <x-theme-toggle variant="icon" />
                    @guest
                        <a href="{{ route('login') }}" class="eb-btn eb-btn-secondary eb-btn-sm" id="headerLoginBtn">
                            Log In
                        </a>
                        <a href="{{ route('register') }}" class="eb-btn eb-btn-primary eb-btn-sm" id="headerRegisterBtn">
                            Sign Up
                        </a>
                    @endguest

                    @auth
                        @include('components.role-switcher', ['user' => Auth::user()])

                        @php
                            $userDashboardRoute = match(Auth::user()->current_context_role ?? Auth::user()->role) {
                                'system_admin' => 'system-admin.dashboard',
                                'admin' => 'admin.dashboard',
                                'event_host' => 'host.dashboard',
                                default => 'attendee.dashboard',
                            };
                        @endphp

                        <a href="{{ route($userDashboardRoute) }}" class="eb-btn eb-btn-secondary eb-btn-sm desktop-only" title="Go to My Dashboard">
                            <x-icon name="dashboard" size="sm" />
                            <span>Dashboard</span>
                        </a>

                        <a href="{{ route('settings.show') }}" class="eb-btn-icon header-action-btn" title="Account Settings" aria-label="Account Settings">
                            <x-icon name="settings" size="sm" />
                        </a>

                        <form class="iu-margin-0 iu-display-inline" action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button type="submit" class="eb-btn-icon header-action-btn" title="Sign Out" aria-label="Sign Out">
                                <x-icon name="logout" size="sm" />
                            </button>
                        </form>
                    @endauth
                </div>
            </header>

            <!-- Main Canvas -->
            <main class="content-canvas" id="main-content" tabindex="-1">
                {{-- Breadcrumbs belong in the page body; a <nav> in <head> is invalid and lands outside the shell. --}}
                @stack('breadcrumbs')
                @foreach(['success', 'status'] as $flashKey)
                    @if(session($flashKey) && is_string(session($flashKey)))
                        <div class="eb-alert eb-alert-success flash-alert flash-success" role="status">
                            <x-icon name="check" size="md" />
                            <span>{{ session($flashKey) }}</span>
                        </div>
                    @endif
                @endforeach

                @if(session('error') || $errors->has('error'))
                    {{-- 'error' is the key controllers use for a refused action; field errors show beside their fields --}}
                    <div class="eb-alert eb-alert-error flash-alert flash-error" role="alert">
                        <x-icon name="alert" size="md" />
                        <span>{{ session('error') ?: $errors->first('error') }}</span>
                    </div>
                @endif

                @yield('content')
            </main>

            <x-site-footer />

            <!-- Customer Mobile Bottom Navigation (Home, My Tickets, Orders, Profile) -->
            <x-customer-bottom-nav :user="Auth::user()" />
        </div>
    </div>

    <!-- Accessible Drawer & Duplicate-Submission Protection -->
    <script nonce="{{ $cspNonce ?? '' }}">
        (function () {
            const mobileQuery = window.matchMedia('(max-width: 1023px)');
            const sidebar = document.getElementById('appSidebar');
            const backdrop = document.getElementById('drawerBackdrop');
            const toggle = document.getElementById('mobileMenuToggle');
            const appMain = document.querySelector('.app-main');
            let lastFocus = null;

            const drawerFocusable = function () {
                if (!sidebar) { return []; }
                return Array.from(sidebar.querySelectorAll(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
                )).filter(el => el.offsetParent !== null || el === document.activeElement);
            };

            const setBackgroundInert = function (inert) {
                // Below 1024px the sidebar becomes a modal drawer: the rest of the
                // page must leave the tab order and the accessibility tree.
                if (!appMain) { return; }
                if (inert) {
                    if ('inert' in appMain) {
                        appMain.inert = true;
                    } else {
                        appMain.setAttribute('aria-hidden', 'true');
                    }
                } else {
                    if ('inert' in appMain) {
                        appMain.inert = false;
                    } else {
                        appMain.removeAttribute('aria-hidden');
                    }
                }
            };

            window.toggleMobileMenu = function () {
                if (!sidebar || !backdrop) { return; }
                const isOpen = sidebar.classList.contains('open');
                const willOpen = !isOpen;

                if (willOpen && !mobileQuery.matches) { return; }

                sidebar.classList.toggle('open', willOpen);
                backdrop.classList.toggle('active', willOpen);

                if (toggle) {
                    toggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                }

                if (mobileQuery.matches) {
                    if (willOpen) {
                        lastFocus = document.activeElement;
                        sidebar.setAttribute('role', 'dialog');
                        sidebar.setAttribute('aria-modal', 'true');
                        sidebar.setAttribute('aria-label', 'Navigation menu');
                        setBackgroundInert(true);
                        // Move focus into the drawer.
                        const first = drawerFocusable()[0];
                        (first || sidebar).focus();
                    } else {
                        sidebar.removeAttribute('role');
                        sidebar.removeAttribute('aria-modal');
                        sidebar.removeAttribute('aria-label');
                        setBackgroundInert(false);
                        if (lastFocus && document.contains(lastFocus)) {
                            lastFocus.focus();
                        } else if (toggle) {
                            toggle.focus();
                        }
                        lastFocus = null;
                    }
                }
            };

            // Escape closes the drawer; Tab is trapped inside it while open.
            document.addEventListener('keydown', function (event) {
                if (!sidebar || !sidebar.classList.contains('open') || !mobileQuery.matches) { return; }

                if (event.key === 'Escape') {
                    event.preventDefault();
                    window.toggleMobileMenu();
                    return;
                }

                if (event.key !== 'Tab') { return; }
                const focusables = drawerFocusable();
                if (!focusables.length) {
                    event.preventDefault();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                const active = document.activeElement;
                if (event.shiftKey && (active === first || !sidebar.contains(active))) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && (active === last || !sidebar.contains(active))) {
                    event.preventDefault();
                    first.focus();
                }
            });

            // If the viewport grows past the breakpoint while open, restore semantics.
            mobileQuery.addEventListener('change', function (event) {
                if (event.matches || !sidebar.classList.contains('open')) { return; }
                sidebar.classList.remove('open');
                if (backdrop) { backdrop.classList.remove('active'); }
                if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
                sidebar.removeAttribute('role');
                sidebar.removeAttribute('aria-modal');
                sidebar.removeAttribute('aria-label');
                setBackgroundInert(false);
            });
        })();

        document.addEventListener('submit', function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) return;
            const submitBtn = form.querySelector('button[type="submit"][data-prevent-double-submit="true"]');
            if (!submitBtn) return;
            if (form.dataset.submitting === 'true') {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = 'true';
            submitBtn.setAttribute('aria-disabled', 'true');
            submitBtn.setAttribute('data-loading', 'true');
        });
    </script>

    @stack('scripts')

    {{-- Offline service worker (network-first shell, API never cached) and web-vitals monitoring. Both defer and
         no-op gracefully where unsupported; the SW only registers on secure origins. --}}
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/service-worker-registration.js')" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/performance-optimizer.js')" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/performance-monitor.js')" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/responsive-utils.js')" defer></script>
    {{-- Mobile enhancements: dynamic viewport, scroll reveals, haptics, engagement analytics. --}}
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/mobile-enhancements.js')" defer></script>
    {{-- Unified confirmation dialog: intercepts data-confirm on forms/links/buttons. --}}
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/confirm-dialog.js')" defer></script>
</body>
</html>
