@extends('layouts.app')
@section('title', 'Two-factor sign-in — EventBite')
@section('page-title', 'Two-factor sign-in')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap); max-width: 640px;">
    @if($enrolled)
        <x-settings-form title="Authenticator app" description="Two-factor sign-in is on — enabled {{ $enrolledAt?->format('M j, Y') ?? 'recently' }}. Each sign-in now needs a 6-digit code after your password." :action="route('two-factor.disable')" method="DELETE">
            <div class="eb-field">
                <label class="eb-label" for="current_password">Confirm with your password to turn off</label>
                <input id="current_password" name="current_password" type="password" required
                       autocomplete="current-password" class="eb-input">
                @error('current_password')<p class="eb-field-error">{{ $message }}</p>@enderror
            </div>
        </x-settings-form>
    @else
        <x-settings-form title="Set up authenticator app" description="Add a second step at sign-in: after your password, you'll enter a 6-digit code from an app like Google Authenticator, Authy, or 1Password." :action="route('two-factor.confirm')">
            <ol class="eb-stack" style="gap: var(--space-3); margin: 0 0 var(--space-4); padding-left: 1.2rem;">
                <li>Install an authenticator app (Google Authenticator, Authy, Microsoft Authenticator, or 1Password).</li>
                <li>Scan the QR code, or enter the key manually.</li>
                <li>Enter the 6-digit code the app shows to finish setup.</li>
            </ol>

            <div style="display:flex; gap: var(--space-5); flex-wrap: wrap; align-items: flex-start; margin-bottom: var(--space-4);">
                <div style="background:#fff; padding: var(--space-3); border-radius: 12px; line-height: 0;">
                    {!! $qrSvg !!}
                </div>
                <div class="eb-stack" style="gap: var(--space-2);">
                    <span class="eb-label">Manual entry key</span>
                    <code style="font-size: 1.05rem; letter-spacing: 0.12em; word-break: break-all;">{{ $secret }}</code>
                </div>
            </div>

            <div class="eb-field">
                <label class="eb-label" for="code">6-digit code from your app</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                       pattern="[0-9]{6}" maxlength="6" required class="eb-input"
                       style="max-width: 220px; font-size: 1.2rem; letter-spacing: 0.35em;">
                @error('code')<p class="eb-field-error">{{ $message }}</p>@enderror
            </div>
        </x-settings-form>
    @endif

    <p class="eb-help-text">
        <a href="{{ route('settings.show') }}">&larr; Back to settings</a>
    </p>
</div>
@endsection
