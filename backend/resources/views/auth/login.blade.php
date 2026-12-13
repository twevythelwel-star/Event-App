@extends('layouts.app')

@section('title', 'Sign In — EventBite')

@section('robots', 'noindex, follow')

@section('content')
<style>
    /* ==========================================================================
       3D Soft Realism & Dark Mode Elevation — Sign In Experience
       ========================================================================== */
    .auth-wrapper {
        max-width: 490px;
        margin: 2rem auto 3.5rem;
        padding: 0 1rem;
    }

    .auth-card {
        background-color: var(--color-surface);
        background-image: var(--gradient-surface-elevated-3d);
        border: 1px solid var(--color-border-strong);
        border-top-color: rgba(255, 255, 255, 0.16);
        border-radius: 24px;
        box-shadow: var(--shadow-elevated);
        padding: 2.25rem 2.25rem 2rem;
        position: relative;
        overflow: hidden;
        color: var(--color-text-primary);
    }

    .auth-card::before {
        content: "";
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 4px;
        background: linear-gradient(90deg, var(--color-accent) 0%, var(--color-info) 50%, var(--color-purple) 100%);
    }

    /* Segmented Top Pill Switcher (Recessed 3D Well) */
    .auth-switcher {
        display: flex;
        background: var(--color-surface-recessed);
        padding: 5px;
        border-radius: 9999px;
        margin-bottom: 1.85rem;
        border: 1px solid var(--color-border);
        box-shadow: var(--shadow-3d-inset);
    }

    .auth-switch-btn {
        flex: 1;
        text-align: center;
        padding: 9px 16px;
        font-size: 0.86rem;
        font-weight: 700;
        border-radius: 9999px;
        text-decoration: none;
        color: var(--color-text-secondary);
        transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
    }

    .auth-switch-btn.active {
        background-color: var(--color-surface-elevated);
        background-image: var(--gradient-secondary-btn-3d);
        color: var(--color-accent);
        border: 1px solid var(--color-accent-border);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.14), 0 4px 12px rgba(2, 6, 14, 0.55);
    }

    .auth-switch-btn:hover:not(.active) {
        color: var(--color-text-primary);
    }

    /* Header & Branding */
    .auth-header {
        text-align: center;
        margin-bottom: 1.75rem;
    }

    .auth-brand-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 12px;
        border-radius: 9999px;
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        background: var(--color-accent-subtle);
        color: var(--color-accent);
        border: 1px solid var(--color-accent-border);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.12);
        margin-bottom: 0.85rem;
    }

    .auth-title {
        font-family: var(--font-display);
        font-size: 1.75rem;
        font-weight: 800;
        letter-spacing: -0.03em;
        color: var(--color-text-primary);
        margin: 0 0 6px;
        line-height: 1.2;
    }

    .auth-subtitle {
        font-size: 0.86rem;
        color: var(--color-text-secondary);
        line-height: 1.5;
        margin: 0;
    }

    /* Social Sign-In Buttons */
    .social-auth-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 10px;
        margin-bottom: 1.5rem;
    }

    .btn-social {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 14px;
        border: 1px solid var(--color-border-strong);
        border-radius: 12px;
        background-color: var(--color-surface);
        background-image: var(--gradient-secondary-btn-3d);
        box-shadow: var(--shadow-btn-secondary);
        font-size: 0.84rem;
        font-weight: 600;
        color: var(--color-text-primary);
        text-decoration: none;
        cursor: pointer;
        transition: all 0.15s ease;
    }

    .btn-social:hover {
        background-color: var(--color-surface-elevated);
        border-color: var(--color-border-strong);
        transform: translateY(-1px);
    }

    /* Modern Divider */
    .auth-divider {
        display: flex;
        align-items: center;
        margin: 1.25rem 0 1.5rem;
        color: var(--color-text-muted);
        font-size: 0.76rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
    }

    .auth-divider::before,
    .auth-divider::after {
        content: "";
        flex: 1;
        height: 1px;
        background: var(--color-border);
    }

    .auth-divider span {
        padding: 0 12px;
    }

    /* Form Fields */
    .form-group {
        margin-bottom: 1.25rem;
    }

    .form-label-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 0.45rem;
    }

    .form-label {
        font-size: 0.78rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: var(--color-text-primary);
        display: block;
    }

    .form-link {
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--color-accent);
        text-decoration: none;
        transition: color 0.15s ease;
    }

    .form-link:hover {
        color: var(--color-accent-hover);
        text-decoration: underline;
    }

    .input-wrapper {
        position: relative;
        display: flex;
        align-items: center;
    }

    .input-icon-left {
        position: absolute;
        left: 14px;
        color: var(--color-text-muted);
        display: flex;
        align-items: center;
        justify-content: center;
        pointer-events: none;
    }

    .auth-input {
        width: 100%;
        padding: 12px 14px 12px 42px;
        background-color: var(--color-surface-recessed);
        background-image: var(--gradient-surface-recessed-3d);
        border: 1px solid var(--color-border);
        border-radius: 12px;
        box-shadow: var(--shadow-3d-inset);
        font-size: 0.92rem;
        color: var(--color-text-primary);
        outline: none;
        transition: all 0.15s ease;
        box-sizing: border-box;
    }

    .auth-input::placeholder {
        color: var(--color-text-muted);
    }

    .auth-input:focus {
        background-color: var(--color-background-secondary);
        background-image: none;
        border-color: var(--color-border-focus);
        box-shadow: var(--shadow-focus);
    }

    .input-toggle-btn {
        position: absolute;
        right: 12px;
        background: transparent;
        border: none;
        padding: 4px;
        color: var(--color-text-secondary);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 6px;
    }

    .input-toggle-btn:hover {
        color: var(--color-text-primary);
    }

    /* Checkbox & Security Row */
    .form-options-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin: 0.4rem 0 1.5rem;
    }

    .checkbox-label {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.82rem;
        color: var(--color-text-secondary);
        cursor: pointer;
        user-select: none;
    }

    .checkbox-label input[type="checkbox"] {
        width: 16px;
        height: 16px;
        accent-color: var(--color-accent);
        cursor: pointer;
    }

    .security-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.74rem;
        font-weight: 600;
        color: var(--color-success-text);
    }

    /* Primary Action CTA (3D Soft Realism Electric Lime Pillow) */
    .btn-submit-auth {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 13px 20px;
        font-size: 0.95rem;
        font-weight: 800;
        color: var(--color-accent-text);
        background-color: var(--color-accent);
        background-image: var(--gradient-accent-3d);
        border: 1px solid var(--color-accent);
        border-radius: 12px;
        cursor: pointer;
        box-shadow: var(--shadow-btn-primary);
        text-shadow: 0 1px 0 rgba(255, 255, 255, 0.35);
        transition: all 0.15s ease;
    }

    .btn-submit-auth:hover {
        background-color: var(--color-accent-hover);
        background-image: var(--gradient-accent-hover-3d);
        transform: translateY(-1px);
        box-shadow: var(--shadow-btn-primary-hover);
    }

    .btn-submit-auth:active {
        transform: translateY(1px);
    }

    /* Alerts */
    .alert-banner {
        padding: 0.85rem 1rem;
        border-radius: 12px;
        font-size: 0.84rem;
        margin-bottom: 1.35rem;
        display: flex;
        align-items: flex-start;
        gap: 0.65rem;
        line-height: 1.45;
    }

    .alert-status {
        background-color: var(--color-success-bg);
        border: 1px solid var(--color-success-border);
        color: var(--color-success-text);
    }

    .alert-danger {
        background-color: var(--color-error-bg);
        border: 1px solid var(--color-error-border);
        color: var(--color-error-text);
    }

    /* Local Demo Presets (Regression Safe — 3D Dark Mode Elevation) */
    .demo-presets-wrap {
        margin-top: 1.75rem;
        padding-top: 1.35rem;
        border-top: 1px solid var(--color-border);
    }

    .demo-presets-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 0.75rem;
    }

    .demo-presets-title {
        font-size: 0.76rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--color-text-secondary);
        display: flex;
        align-items: center;
        gap: 0.35rem;
    }

    .demo-presets-pill {
        font-size: 0.68rem;
        font-weight: 700;
        padding: 0.2rem 0.55rem;
        border-radius: 9999px;
        background: var(--color-purple-surface);
        color: var(--color-purple-text);
        border: 1px solid var(--color-purple-border);
    }

    .demo-presets-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0.65rem;
    }

    @media (max-width: 480px) {
        .demo-presets-grid {
            grid-template-columns: 1fr;
        }
        .social-auth-grid {
            grid-template-columns: 1fr;
        }
    }

    .demo-preset-card {
        padding: 0.75rem;
        border-radius: 12px;
        text-align: left;
        cursor: pointer;
        border: 1px solid var(--color-border);
        background-color: var(--color-background-secondary);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.08), 0 4px 12px rgba(2, 6, 14, 0.4);
        transition: all 0.15s ease;
        display: flex;
        flex-direction: column;
        gap: 0.2rem;
    }

    .demo-preset-card:hover {
        transform: translateY(-2px);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.14), 0 8px 18px rgba(2, 6, 14, 0.55);
    }

    .demo-preset-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 0.15rem;
    }

    .demo-preset-label {
        font-size: 0.78rem;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 0.35rem;
    }

    .demo-preset-tag {
        font-size: 0.65rem;
        font-weight: 700;
        padding: 0.1rem 0.4rem;
        border-radius: 4px;
        text-transform: uppercase;
    }

    .demo-preset-email {
        font-size: 0.72rem;
        color: var(--color-text-secondary);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .demo-preset-blurb {
        font-size: 0.68rem;
        color: var(--color-text-muted);
        line-height: 1.35;
        margin-top: 0.15rem;
    }

    .fill-notification {
        display: none;
        align-items: center;
        justify-content: center;
        gap: 0.4rem;
        padding: 0.5rem 0.75rem;
        margin-top: 0.75rem;
        background: var(--color-success-bg);
        border: 1px solid var(--color-success-border);
        border-radius: 8px;
        font-size: 0.76rem;
        font-weight: 600;
        color: var(--color-success-text);
        animation: fadeIn 0.2s ease-in-out;
    }

    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(-4px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>

<div class="auth-wrapper">
    <div class="auth-card">
        <!-- Segmented Tab Bar Switcher (Dribbble Architecture) -->
        <div class="auth-switcher">
            <a href="{{ route('login') }}" class="auth-switch-btn active" aria-current="page">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
                    <polyline points="10 17 15 12 10 7"/>
                    <line x1="15" x2="3" y1="12" y2="12"/>
                </svg>
                <span>Sign In</span>
            </a>
            <a href="{{ route('register') }}" class="auth-switch-btn">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <line x1="19" x2="19" y1="8" y2="14"/>
                    <line x1="22" x2="16" y1="11" y2="11"/>
                </svg>
                <span>Create Account</span>
            </a>
        </div>

        <!-- Header -->
        <div class="auth-header">
            <span class="auth-brand-badge">
                <x-brand-logo variant="icon" class="auth-brand-icon" />
                <span>EventBite Platform</span>
            </span>
            <h1 class="auth-title">Welcome Back</h1>
            <p class="auth-subtitle">Sign in to view tickets, kitchen orders, or management desks.</p>
        </div>

        {{-- Status Notification --}}
        @if (session('status'))
            <div class="alert-banner alert-status" role="status">
                <svg class="iu-flex-shrink-0 iu-margin-top-1px" width="18" height="18" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                </svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        {{-- Error Summary --}}
        @if ($errors->any())
            <div class="alert-banner alert-danger" role="alert">
                <svg class="iu-flex-shrink-0 iu-margin-top-1px" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <div>
                    @foreach ($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Social sign-in: rendered only for providers with credentials configured --}}
        @php $enabledProviders = collect(\App\Services\SocialAuthService::PROVIDERS)->filter(fn ($p) => \App\Services\SocialAuthService::providerEnabled($p)); @endphp
        @if($enabledProviders->isNotEmpty())
            <div class="social-auth-grid">
                @foreach($enabledProviders as $provider)
                    <a href="{{ route('social.redirect', $provider) }}" class="btn-social">
                        @if($provider === 'google')
                            <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.27-4.74 3.27-8.1Z"/><path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23Z"/><path fill="#FBBC05" d="M5.84 14.1a6.6 6.6 0 0 1 0-4.2V7.06H2.18a11 11 0 0 0 0 9.88l3.66-2.84Z"/><path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.06l3.66 2.84C6.71 7.3 9.14 5.38 12 5.38Z"/></svg>
                        @else
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.05 12.54c-.03-2.89 2.36-4.27 2.47-4.34-1.35-1.97-3.44-2.24-4.18-2.27-1.78-.18-3.47 1.05-4.37 1.05-.9 0-2.29-1.02-3.77-1-1.94.03-3.72 1.13-4.72 2.86-2.01 3.49-.51 8.66 1.45 11.49.96 1.39 2.1 2.95 3.6 2.89 1.45-.06 2-.94 3.75-.94s2.24.94 3.77.91c1.56-.03 2.55-1.41 3.5-2.81 1.1-1.61 1.55-3.17 1.58-3.25-.04-.02-3.02-1.16-3.05-4.59ZM14.16 4.06c.8-.97 1.34-2.32 1.19-3.66-1.15.05-2.55.77-3.38 1.74-.74.86-1.39 2.23-1.22 3.55 1.29.1 2.6-.65 3.41-1.63Z"/></svg>
                        @endif
                        <span>{{ $provider === 'google' ? 'Google' : 'Apple' }}</span>
                    </a>
                @endforeach
            </div>
            <div class="auth-divider"><span>or sign in with email</span></div>
        @endif

        {{-- Main Sign-In Form --}}
        <form method="POST" action="{{ route('login') }}" id="loginForm">
            @csrf

            <!-- Email Address Field -->
            <div class="form-group">
                <label for="email" class="form-label">Email Address</label>
                <div class="input-wrapper">
                    <span class="input-icon-left">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect width="20" height="16" x="2" y="4" rx="2"/>
                            <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>
                        </svg>
                    </span>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="{{ old('email') }}"
                        required
                        autofocus
                        autocomplete="email"
                        placeholder="name@example.com"
                        class="auth-input"
                    >
                </div>
            </div>

            <!-- Password Field -->
            <div class="form-group">
                <div class="form-label-row">
                    <label for="password" class="form-label">Password</label>
                    <a href="{{ route('password.request') }}" class="form-link">Forgot password?</a>
                </div>
                <div class="input-wrapper">
                    <span class="input-icon-left">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect width="18" height="11" x="3" y="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                    </span>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        required
                        autocomplete="current-password"
                        placeholder="••••••••••••"
                        class="auth-input iu-padding-right-42px"
                       
                    >
                    <button
                        type="button"
                        id="togglePasswordBtn"
                        class="input-toggle-btn"
                        aria-label="Toggle password visibility"
                        title="Show / hide password"
                        data-csp-click="togglePasswordVisibility"
                    >
                        <svg id="eyeIcon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <svg class="iu-display-none" id="eyeOffIcon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/>
                            <path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/>
                            <path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/>
                            <line x1="2" x2="22" y1="2" y2="22"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Remember & Security Row -->
            <div class="form-options-row">
                <label for="remember" class="checkbox-label">
                    <input type="checkbox" id="remember" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                    <span>Remember this device</span>
                </label>

                <span class="security-badge">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/>
                        <path d="m9 12 2 2 4-4"/>
                    </svg>
                    <span>256-Bit SSL</span>
                </span>
            </div>

            <!-- Sign In Submit Button -->
            <button type="submit" class="btn-submit-auth" id="submitLoginBtn">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
                    <polyline points="10 17 15 12 10 7"/>
                    <line x1="15" x2="3" y1="12" y2="12"/>
                </svg>
                <span>Sign In to Account</span>
            </button>
        </form>

        {{-- Passwordless sign-in: Passkey (Face ID / Touch ID), Email Magic Link, or 6-digit SMS Code --}}
        <div class="iu-margin-top-1-25rem" id="passkeyLoginWrap">
            <button type="button" id="passkeyLoginBtn" class="btn-social iu-width-100"
                    data-options-url="{{ route('passkey.login.options') }}"
                    data-verify-url="{{ route('passkey.login.verify') }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="8" cy="15" r="4"/><path d="m10.85 12.15 8.65-8.65"/><path d="m18 5 2 2"/><path d="m15 8 2 2"/>
                </svg>
                <span>Sign in with a Passkey (Face ID / Touch ID)</span>
            </button>
            <p id="passkeyLoginError" class="eb-field-error iu-display-none" role="alert"></p>
        </div>

        <details class="iu-margin-top-1-25rem">
            <summary class="iu-cursor-pointer iu-font-size-0-84rem iu-font-weight-600 iu-color-var-color-text-secondary iu-text-align-center">
                Sign in without a password (email link or SMS code)
            </summary>
            <form class="iu-margin-top-0-75rem" method="POST" action="{{ route('magic-link.send') }}">
                @csrf
                <div class="form-group iu-margin-bottom-0-75rem">
                    <label for="magic_email" class="form-label">Email Address</label>
                    <input type="email" id="magic_email" name="email" required autocomplete="email"
                           placeholder="name@example.com" class="auth-input">
                </div>
                <button type="submit" class="btn-social iu-width-100">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>
                    </svg>
                    <span>Email me a sign-in link</span>
                </button>
                <p class="iu-font-size-0-74rem iu-color-var-color-text-muted iu-text-align-center iu-margin-0-6rem-0-0">The link works once and expires in 15 minutes.</p>
            </form>

            <div class="auth-divider"><span>or use mobile SMS</span></div>

            <form method="POST" action="{{ route('sms-otp.send') }}">
                @csrf
                <div class="form-group iu-margin-bottom-0-75rem">
                    <label for="sms_otp_phone" class="form-label">Mobile Number</label>
                    <input type="tel" id="sms_otp_phone" name="phone" required autocomplete="tel"
                           placeholder="+1 305 555 0100" class="auth-input">
                </div>
                <button type="submit" class="btn-social iu-width-100">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect width="14" height="20" x="5" y="2" rx="2"/><path d="M12 18h.01"/>
                    </svg>
                    <span>Text me a 6-digit code</span>
                </button>
                <p class="iu-font-size-0-74rem iu-color-var-color-text-muted iu-text-align-center iu-margin-0-6rem-0-0">One-time 6-digit SMS code, valid for 10 minutes.</p>
            </form>
        </details>

        <!-- Notification pill when demo credentials clicked -->
        <div id="fillNotification" class="fill-notification" role="status">
            <svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
            </svg>
            <span id="fillNotificationText">Credentials filled</span>
        </div>

        {{-- Local-development login presets: strictly rendered in APP_ENV=local per regression test invariants --}}
        @if (app()->environment('local'))
            @php
                $demoPassword = \Database\Seeders\DemoAccountsSeeder::DEMO_PASSWORD;
                $loginPresets = [
                    [
                        'label' => 'Event Host',
                        'tag' => 'Organizer',
                        'email' => 'host@islandevents.example',
                        'password' => $demoPassword,
                        'blurb' => 'Kitchen prep, menus & cash receipts',
                        'color' => 'var(--color-warning-text)',
                        'bg' => 'rgba(245, 158, 11, 0.12)',
                        'border' => 'rgba(245, 158, 11, 0.35)',
                        'icon' => '🎪'
                    ],
                    [
                        'label' => 'Attendee',
                        'tag' => 'Guest',
                        'email' => 'attendee@islandevents.example',
                        'password' => $demoPassword,
                        'blurb' => 'Orders, active tickets & QR pass',
                        'color' => 'var(--color-success-text)',
                        'bg' => 'rgba(34, 197, 94, 0.12)',
                        'border' => 'rgba(34, 197, 94, 0.35)',
                        'icon' => '🎟️'
                    ],
                    [
                        'label' => 'Administrator',
                        'tag' => 'Ops',
                        'email' => 'admin@islandevents.example',
                        'password' => $demoPassword,
                        'blurb' => 'Disputes, host approval & moderation',
                        'color' => 'var(--color-info-text)',
                        'bg' => 'rgba(56, 189, 248, 0.12)',
                        'border' => 'rgba(56, 189, 248, 0.35)',
                        'icon' => '📋'
                    ],
                    [
                        'label' => 'System Admin',
                        'tag' => 'Root',
                        'email' => config('events.system_admin.email'),
                        'password' => config('events.system_admin.password') ?: $demoPassword,
                        'blurb' => 'Platform health, logs & provisioning',
                        'color' => 'var(--color-purple-text)',
                        'bg' => 'rgba(139, 92, 246, 0.14)',
                        'border' => 'rgba(139, 92, 246, 0.38)',
                        'icon' => '🛡️'
                    ],
                ];
            @endphp
            <div class="demo-presets-wrap">
                <div class="demo-presets-header">
                    <span class="demo-presets-title">
                        <span>✨</span>
                        <span>Local Demo Accounts</span>
                    </span>
                    <span class="demo-presets-pill">Click to Pre-Fill</span>
                </div>

                <div class="demo-presets-grid">
                    @foreach ($loginPresets as $preset)
                        <button
                            type="button"
                            data-csp-click="fillCredentials"
                            data-csp-args='@json([$preset["email"], $preset["password"], $preset["label"]])'
                            class="demo-preset-card"
                            style="border-color: {{ $preset['border'] }}; background-color: {{ $preset['bg'] }};"
                        >
                            <div class="demo-preset-top">
                                <span class="demo-preset-label" style="color: {{ $preset['color'] }};">
                                    <span>{{ $preset['icon'] }}</span>
                                    <span>{{ $preset['label'] }}</span>
                                </span>
                                <span class="demo-preset-tag iu-background-rgba-7-17-31-0-65" style="color: {{ $preset['color'] }}; border: 1px solid {{ $preset['border'] }}">
                                    {{ $preset['tag'] }}
                                </span>
                            </div>
                            <div class="demo-preset-email" style="color: {{ $preset['color'] }};">
                                {{ $preset['email'] }}
                            </div>
                            <div class="demo-preset-blurb">
                                {{ $preset['blurb'] }}
                            </div>
                        </button>
                    @endforeach
                </div>

                <p class="iu-font-size-0-72rem iu-color-var-color-text-muted iu-text-align-center iu-margin-top-0-65rem">
                    Local development only. Click any card to fill credentials and test perspectives.
                </p>
            </div>
        @endif
    </div>
</div>

<script nonce="{{ $cspNonce ?? '' }}">
function fillCredentials(email, password, label) {
    var emailField = document.getElementById('email');
    var passwordField = document.getElementById('password');
    var notification = document.getElementById('fillNotification');
    var notificationText = document.getElementById('fillNotificationText');

    if (emailField && passwordField) {
        emailField.value = email;
        passwordField.value = password;
        emailField.focus();

        if (notification && notificationText) {
            notificationText.textContent = 'Loaded ' + (label || 'demo') + ' credentials into form.';
            notification.style.display = 'inline-flex';
            setTimeout(function() {
                notification.style.display = 'none';
            }, 3500);
        }
    }
}

function togglePasswordVisibility() {
    var passwordField = document.getElementById('password');
    var eyeIcon = document.getElementById('eyeIcon');
    var eyeOffIcon = document.getElementById('eyeOffIcon');
    if (!passwordField) return;

    if (passwordField.type === 'password') {
        passwordField.type = 'text';
        if (eyeIcon) eyeIcon.style.display = 'none';
        if (eyeOffIcon) eyeOffIcon.style.display = 'block';
    } else {
        passwordField.type = 'password';
        if (eyeIcon) eyeIcon.style.display = 'block';
        if (eyeOffIcon) eyeOffIcon.style.display = 'none';
    }
}

(function () {
    var btn = document.getElementById('passkeyLoginBtn');
    var wrap = document.getElementById('passkeyLoginWrap');
    var errEl = document.getElementById('passkeyLoginError');
    if (!btn || !wrap) return;
    if (!window.PublicKeyCredential || !navigator.credentials) {
        wrap.classList.add('iu-display-none');
        return;
    }

    function b64urlToBuf(str) {
        var b64 = str.replace(/-/g, '+').replace(/_/g, '/');
        while (b64.length % 4) b64 += '=';
        var bin = window.atob(b64);
        var bytes = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        return bytes.buffer;
    }

    function bufToB64url(buf) {
        var bytes = new Uint8Array(buf);
        var bin = '';
        for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
        return window.btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function showErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg;
        errEl.classList.remove('iu-display-none');
    }

    btn.addEventListener('click', function () {
        if (errEl) errEl.classList.add('iu-display-none');
        var csrf = document.querySelector('input[name="_token"]')?.value || '';
        var emailVal = (document.getElementById('email')?.value || '').trim();
        btn.disabled = true;

        fetch(btn.dataset.optionsUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf
            },
            body: JSON.stringify(emailVal ? { email: emailVal } : {})
        })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('Could not start passkey sign-in.')); })
        .then(function (pubKey) {
            pubKey.challenge = b64urlToBuf(pubKey.challenge);
            if (Array.isArray(pubKey.allowCredentials)) {
                pubKey.allowCredentials = pubKey.allowCredentials.map(function (c) {
                    return Object.assign({}, c, { id: b64urlToBuf(c.id) });
                });
            }
            return navigator.credentials.get({ publicKey: pubKey });
        })
        .then(function (assertion) {
            if (!assertion) throw new Error('Passkey sign-in was cancelled.');
            return fetch(btn.dataset.verifyUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                body: JSON.stringify({
                    credential_id: bufToB64url(assertion.rawId),
                    client_data_json: bufToB64url(assertion.response.clientDataJSON),
                    authenticator_data: bufToB64url(assertion.response.authenticatorData),
                    signature: bufToB64url(assertion.response.signature)
                })
            });
        })
        .then(function (r) { return r.json().then(function (body) { return { ok: r.ok, body: body }; }); })
        .then(function (res) {
            if (!res.ok) throw new Error(res.body.error || 'Passkey verification failed.');
            window.location.assign(res.body.redirect || '/');
        })
        .catch(function (err) {
            if (err && err.name === 'NotAllowedError') {
                showErr('Passkey prompt cancelled or no passkey found on this device.');
            } else {
                showErr((err && err.message) || 'Could not sign in with passkey.');
            }
        })
        .finally(function () { btn.disabled = false; });
    });
})();
</script>
@endsection
