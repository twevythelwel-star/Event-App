@extends('layouts.app')

@section('title', 'Account settings — EventBite')
@section('page-title', 'Settings')

@php
    $user = Auth::user();
    $isSystemAdmin = $user->hasRole(\App\Enums\AccountType::SYSTEM_ADMIN);
    $isAdmin = $user->hasRole(\App\Enums\AccountType::ADMINISTRATOR);
    $profileTickets = collect($walletOrders ?? []);
    $sections = array_filter([
        'profile' => 'Profile',
        'tickets' => 'My Tickets (' . $profileTickets->count() . ')',
        'appearance' => 'Appearance',
        'security' => 'Security',
        'notifications' => 'Notifications',
        'payments' => $hostOrganizer ? 'Event payments & refunds' : 'Payment methods',
        'activity' => 'Activity',
        'privacy' => 'Privacy & support',
        'host' => $hostOrganizer ? 'Event defaults' : null,
        'storefront' => $hostOrganizer ? 'Public page' : null,
        'team' => $hostOrganizer ? 'Team & co-hosts' : null,
        'developers' => ($canManageIntegrations ?? false) ? 'Developers' : null,
        'access' => ($isAdmin || $isSystemAdmin) ? 'Administration access' : null,
    ]);
    $timezones = ['America/New_York' => 'Eastern', 'America/Chicago' => 'Central', 'America/Denver' => 'Mountain',
        'America/Phoenix' => 'Arizona', 'America/Los_Angeles' => 'Pacific', 'America/Anchorage' => 'Alaska', 'Pacific/Honolulu' => 'Hawaii'];
    $toggle = function (string $name, string $label, bool $checked, ?string $help = null) {
        return view('components.settings-toggle', compact('name', 'label', 'checked', 'help'))->render();
    };
@endphp

@section('content')
<div class="eb-stack iu-gap-var-layout-section-gap">
    <x-page-header title="Settings" :badge="$user->getActiveRole()->label()"
                   description="Your profile and password{{ $hostOrganizer ? ', and the defaults, payment instructions and refund policy for ' . $hostOrganizer->name : '' }}." />

    <nav aria-label="Settings sections" class="eb-cluster iu-gap-var-space-2">
        @foreach($sections as $id => $label)
            <a href="#{{ $id }}" class="eb-btn eb-btn-secondary eb-btn-sm">{{ $label }}</a>
        @endforeach
    </nav>

    <section id="profile">
        <x-settings-form title="Profile" description="Your name, photo, sign-in email and mobile number." :action="route('settings.profile')">
            <div class="eb-cluster iu-gap-var-space-4 iu-margin-bottom-var-space-4">
                <span id="profile-avatar-preview" class="eb-avatar iu-width-64px iu-height-64px iu-font-size-1-25rem">
                    @if($user->avatar_url)<img class="iu-width-100 iu-height-100 iu-object-fit-cover iu-border-radius-inherit iu-display-block" id="profile-avatar-img" src="{{ $user->avatar_url }}" alt="" width="64" height="64" loading="lazy" decoding="async">@else<span id="profile-avatar-initial">{{ strtoupper(mb_substr($user->name, 0, 1)) }}</span>@endif
                </span>
                <div class="eb-stack iu-gap-2px">
                    <strong>Your photo</strong>
                    <span class="eb-help-text eb-m-0">Shown next to your name on orders and reviews.</span>
                </div>
            </div>
            <div class="eb-grid-2">
                <x-form-field name="avatar_url" type="url" label="Photo URL" :value="old('avatar_url', $user->avatar_url)" placeholder="https://…"
                              help="Paste a link to a photo. Leave empty to use your initials." />
                <x-form-field name="name" label="Full name" :value="old('name', $user->name)" :required="true" />
                <x-form-field name="email" type="email" label="Email address" :value="old('email', $user->email)" :required="true"
                              help="You sign in with this address and receipts are sent to it." />
                <x-form-field name="phone" type="tel" label="Mobile number" :value="old('phone', $user->phone)" placeholder="+1 305 555 0100"
                              help="Used for order and pickup messages." />
                <x-form-field name="preferred_display_currency" type="select" label="Display currency"
                              :value="old('preferred_display_currency', $user->preferred_display_currency ?? 'USD')"
                              :options="collect(\App\Support\Currency::supportedCodes())->mapWithKeys(fn ($code) => [$code => $code . ' — ' . \App\Support\Currency::of($code)->name])->all()"
                              help="Only changes how amounts are shown. You are always charged in the event's currency." />
            </div>
        </x-settings-form>

        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Upload a photo</h2>
                    <p class="eb-card-subtitle card-subtitle">JPEG, PNG or WebP up to 2 MB. Images are resized automatically. This replaces the photo URL above.</p>
                </div>
            </div>
            <form action="{{ route('settings.avatar.upload') }}" method="POST" enctype="multipart/form-data" class="eb-cluster iu-gap-var-space-3 iu-flex-wrap-wrap iu-align-items-flex-end">
                @csrf
                <label class="eb-form-field iu-flex-1 iu-min-width-220px">Photo file
                    <input type="file" name="avatar" class="eb-input" accept="image/jpeg,image/png,image/webp" required>
                </label>
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Upload photo</button>
                @if($user->avatar_url)
                    <button type="submit" form="avatar-remove-form" class="eb-btn eb-btn-secondary">Remove photo</button>
                @endif
            </form>
            @if($user->avatar_url)
                <form id="avatar-remove-form" action="{{ route('settings.avatar.remove') }}" method="POST">
                    @csrf @method('DELETE')
                </form>
            @endif
        </div>
    </section>

    <section id="tickets" aria-labelledby="profile-tickets-heading">
        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="profile-tickets-heading" class="eb-card-title card-title">My Tickets &amp; Digital Passes</h2>
                    <p class="eb-card-subtitle card-subtitle">Passes you have bought under your profile. Tap any stacked pass to unfold its event artwork, purchased items, and ticket link.</p>
                </div>
                <div class="eb-cluster iu-gap-var-space-2">
                    <x-button variant="secondary" size="sm" icon="tickets" :href="route('tickets.collection')">Full collection</x-button>
                    <x-button variant="ghost" size="sm" icon="wallet" :href="route('wallet.index')">Wallet</x-button>
                </div>
            </div>
            @if($profileTickets->isNotEmpty())
                <x-wallet-stack :entries="$profileTickets" id="profile-settings-wallet-stack" />
            @else
                <x-empty-state icon="tickets" illustration="tickets" title="No tickets bought yet" description="Passes and advance food orders you purchase appear right here in your profile wallet stack.">
                    <x-button variant="primary" size="sm" icon="events" :href="route('events.index')">Browse events</x-button>
                </x-empty-state>
            @endif
        </div>
    </section>

    <section id="appearance">
        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Appearance</h2>
                    <p class="eb-card-subtitle card-subtitle">Choose how EventBite looks on this device. "System" follows your operating system's light or dark setting.</p>
                </div>
            </div>
            <x-theme-toggle variant="segmented" label="Color theme" />
            <p class="eb-help-text iu-margin-top-var-space-3 iu-margin-bottom-0">Your choice is saved in this browser only and applies instantly — no reload needed.</p>
        </div>
    </section>

    <section id="security">
        <x-settings-form title="Password" description="Use at least 10 characters. Changing it signs you out on every other device." :action="route('settings.password')">
            <div class="eb-grid-3">
                <x-form-field name="current_password" type="password" label="Current password" :required="true" />
                <x-form-field name="new_password" type="password" label="New password" :required="true" :min="10" />
                <x-form-field name="new_password_confirmation" type="password" label="Confirm new password" :required="true" />
            </div>
        </x-settings-form>

        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Signed-in devices</h2>
                    <p class="eb-card-subtitle card-subtitle">End every session except this one — useful if you lost a device or suspect someone else has access.</p>
                </div>
            </div>
            <form action="{{ route('settings.sessions.revoke-others') }}" method="POST">
                @csrf
                <button type="submit" class="eb-btn eb-btn-secondary" data-prevent-double-submit="true">Sign out other devices</button>
            </form>
        </div>

        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6" id="sign-in-methods">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Sign-in methods</h2>
                    <p class="eb-card-subtitle card-subtitle">Your password and emailed sign-in links always work. Linked accounts are another way in; two-factor sign-in still applies to every method, and we email you whenever one is added or removed.</p>
                </div>
            </div>
            @error('unlink_password')<p class="eb-field-error">{{ $message }}</p>@enderror
            <ul class="eb-stack iu-list-style-none iu-padding-0 iu-margin-0 iu-gap-var-space-3">
                @foreach(array_unique(array_merge($linkableProviders, $linkedProviders->keys()->all())) as $provider)
                    @php $providerLabel = \App\Services\SocialAuthService::label($provider); @endphp
                    <li class="eb-cluster iu-justify-content-space-between iu-gap-var-space-3 iu-flex-wrap-wrap iu-align-items-center" data-provider="{{ $provider }}">
                        <div>
                            <strong>{{ $providerLabel }}</strong>
                            @if($linkedProviders->has($provider))
                                <span class="eb-badge eb-badge-success">Linked</span>
                                <span class="eb-help-text">since {{ \Illuminate\Support\Carbon::parse($linkedProviders[$provider])->format('M j, Y') }}</span>
                            @else
                                <span class="eb-badge eb-badge-secondary">Not linked</span>
                            @endif
                        </div>
                        @if($linkedProviders->has($provider))
                            <form method="POST" action="{{ route('settings.social.unlink', $provider) }}" class="eb-cluster iu-gap-var-space-2 iu-align-items-center">
                                @csrf @method('DELETE')
                                <label class="sr-only" for="unlink-{{ $provider }}">Password to remove {{ $providerLabel }}</label>
                                <input id="unlink-{{ $provider }}" type="password" name="current_password" required autocomplete="current-password" class="eb-input iu-max-width-200px" placeholder="Your password">
                                <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Remove</button>
                            </form>
                        @else
                            <a href="{{ route('settings.social.link', $provider) }}" class="eb-btn eb-btn-secondary eb-btn-sm">Link {{ $providerLabel }}</a>
                        @endif
                    </li>
                @endforeach
                @if($linkableProviders === [] && $linkedProviders->isEmpty())
                    <li class="eb-help-text">Google and Apple sign-in are not switched on for EventBite yet.</li>
                @endif
            </ul>
        </div>

        @php $tfaEnrolled = $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null; @endphp
        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6" id="passkeys-card">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Passkeys (Face ID, Touch ID &amp; security keys)</h2>
                    <p class="eb-card-subtitle card-subtitle">Sign in with one tap using your phone, laptop biometrics or a hardware security key — phishing-resistant and no password to type.</p>
                </div>
                <span class="eb-badge {{ ($passkeys ?? collect())->isNotEmpty() ? 'eb-badge-success' : 'eb-badge-secondary' }}">
                    {{ ($passkeys ?? collect())->count() }} registered
                </span>
            </div>

            @if(($passkeys ?? collect())->isNotEmpty())
                <ul class="eb-stack iu-list-style-none iu-padding-0 iu-margin-0 iu-gap-var-space-3 iu-margin-bottom-var-space-4">
                    @foreach($passkeys as $pk)
                        <li class="eb-cluster iu-justify-content-space-between iu-gap-var-space-3 iu-flex-wrap-wrap iu-align-items-center" data-passkey-id="{{ $pk->id }}">
                            <div>
                                <strong>{{ $pk->name }}</strong>
                                <span class="eb-help-text">
                                    · added {{ $pk->created_at?->format('M j, Y') }}
                                    @if($pk->last_used_at) · last used {{ $pk->last_used_at->diffForHumans() }} @endif
                                </span>
                            </div>
                            <form method="POST" action="{{ route('settings.passkeys.destroy', $pk->id) }}" data-confirm="Remove passkey '{{ $pk->name }}'? You can still sign in with your password or another method." data-confirm-destructive>
                                @csrf @method('DELETE')
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-wrap iu-align-items-center" id="registerPasskeyControls">
                <label class="sr-only" for="passkey-device-name">Passkey label</label>
                <input type="text" id="passkey-device-name" class="eb-input iu-max-width-240px" maxlength="120" placeholder="e.g. iPhone Face ID, MacBook">
                <button type="button" id="registerPasskeyBtn" class="eb-btn eb-btn-secondary eb-btn-sm"
                        data-options-url="{{ route('settings.passkeys.options') }}"
                        data-store-url="{{ route('settings.passkeys.store') }}">
                    Add a passkey on this device
                </button>
            </div>
            <p id="registerPasskeyError" class="eb-field-error iu-display-none" role="alert"></p>
        </div>

        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Two-factor sign-in</h2>
                    <p class="eb-card-subtitle card-subtitle">
                        {{ $tfaEnrolled ? 'On — a 6-digit code from your authenticator app is required at every sign-in.' : 'Add a second step at sign-in with an authenticator app. Recommended for hosts and administrators.' }}
                    </p>
                </div>
                <span class="eb-badge {{ $tfaEnrolled ? 'eb-badge-success' : 'eb-badge-secondary' }}">{{ $tfaEnrolled ? 'On' : 'Off' }}</span>
            </div>
            <a href="{{ route('two-factor.setup') }}" class="eb-btn eb-btn-secondary">{{ $tfaEnrolled ? 'Manage two-factor sign-in' : 'Set up two-factor sign-in' }}</a>
        </div>
    </section>

    <section id="notifications">
        <x-settings-form title="Notifications" description="Choose which messages EventBite sends you. Order updates are always on — they confirm your purchases." :action="route('settings.notifications')">
            @foreach($notificationMeta as $key => $meta)
                @php $prefName = 'notifications[' . $key . ']'; @endphp
                @if($meta['locked'])
                    <div class="eb-form-group">
                        <label class="eb-choice-label">
                            <input type="checkbox" class="eb-checkbox" checked disabled>
                            <span>{{ $meta['label'] }}</span>
                            <span class="eb-badge eb-badge-secondary">Always on</span>
                        </label>
                        @if(!empty($meta['help']))<p class="eb-help-text">{{ $meta['help'] }}</p>@endif
                    </div>
                @else
                    {!! $toggle($prefName, $meta['label'], (bool) old($prefName, $notificationPrefs[$key] ?? false), $meta['help']) !!}
                @endif
            @endforeach
        </x-settings-form>

        @if(\App\Services\Notifications\WebPush\WebPushSender::configured())
            <div class="eb-panel card settings-card iu-margin-top-var-space-4"
                 data-webpush
                 data-public-key="{{ config('services.webpush.public_key') }}"
                 data-subscribe-url="{{ route('push.subscribe') }}">
                <div class="eb-card-header card-header">
                    <div>
                        <h3 class="eb-card-title card-title">Lock-screen alerts</h3>
                        <p class="eb-card-subtitle card-subtitle">Get a notification on this phone or computer, even with EventBite closed, when your food is ready, when your ticket is scanned at the gate, and when a ticket changes. Turn it on separately on each device.</p>
                    </div>
                </div>
                <div class="eb-cluster iu-gap-var-space-3 iu-align-items-center">
                    <button type="button" class="eb-btn eb-btn-secondary" data-webpush-toggle disabled>Checking this device…</button>
                    <p class="eb-help-text eb-m-0" role="status" aria-live="polite" data-webpush-status></p>
                </div>
            </div>
            @push('scripts')
                <script nonce="{{ $cspNonce ?? '' }}" src="{{ asset('js/web-push.js') }}" defer></script>
            @endpush
        @endif
    </section>

    @if(!$hostOrganizer)
        <section id="payments">
            <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 class="eb-card-title card-title">Payment methods</h2>
                        <p class="eb-card-subtitle card-subtitle">How you have paid for orders on this account.</p>
                    </div>
                </div>
                @if($paymentMethodsUsed->isEmpty())
                    <p class="eb-help-text eb-m-0">No payments yet. Your payment details are never stored — you choose a method each time you check out.</p>
                @else
                    <ul class="eb-cluster iu-list-style-none iu-padding-0 iu-margin-0 iu-gap-var-space-2">
                        @foreach($paymentMethodsUsed as $method)
                            <li class="eb-badge eb-badge-secondary">{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $method)) }}</li>
                        @endforeach
                    </ul>
                    <p class="eb-help-text iu-margin-top-var-space-3 iu-margin-bottom-0">EventBite does not store card or wallet details — payment credentials stay with the payment provider.</p>
                @endif
            </div>
        </section>
    @endif

    <section id="activity">
        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Activity history</h2>
                    <p class="eb-card-subtitle card-subtitle">Security and account events recorded for your sign-in — password changes, session revocations and profile edits.</p>
                </div>
            </div>
            @if($activity->isEmpty())
                <p class="eb-help-text eb-m-0">No recorded activity yet.</p>
            @else
                <ul class="iu-list-style-none iu-padding-0 iu-margin-0">
                    @foreach($activity as $entry)
                        <li class="eb-cluster iu-justify-content-space-between iu-padding-var-space-2-0 iu-border-bottom-1px-solid-var-border-color-rgba-128-128-128-15">
                            <span>{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $entry->action)) }}</span>
                            <span class="eb-help-text eb-m-0">{{ $entry->created_at?->diffForHumans() }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>

    <section id="privacy">
        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Privacy &amp; support</h2>
                    <p class="eb-card-subtitle card-subtitle">Your data rights and how to reach us.</p>
                </div>
            </div>
            <div class="eb-stack">
                <div class="eb-cluster iu-gap-var-space-4 iu-flex-wrap-wrap">
                    <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('legal.show', 'privacy') }}">Privacy policy</a>
                    <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('legal.show', 'terms') }}">Terms of service</a>
                    <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('legal.show', 'cancellations-refunds') }}">Cancellations &amp; refunds</a>
                    <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('settings.export') }}">Download my data (JSON)</a>
                </div>
                <p class="eb-help-text eb-m-0">The export contains your profile, orders, settings and support history. For order or ticket problems, use the support form below or contact the event organizer who handled your order.</p>
            </div>
        </div>

        <div class="eb-panel card settings-card iu-margin-bottom-var-space-6">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Contact support</h2>
                    <p class="eb-card-subtitle card-subtitle">Questions about your account, billing or the platform. Order-specific issues (refunds, wrong tickets) go through the event's order page or its organizer.</p>
                </div>
            </div>
            <form action="{{ route('settings.support') }}" method="POST" class="eb-stack iu-gap-var-space-3">
                @csrf
                <div class="eb-grid-2">
                    <label class="eb-form-field">Category
                        <select name="category" class="eb-input">
                            @foreach(['general' => 'General question', 'billing' => 'Billing & payments', 'account' => 'Account problem', 'event' => 'Event issue', 'privacy' => 'Privacy request', 'other' => 'Something else'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('category', 'general') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-form-field name="subject" label="Subject" :value="old('subject')" :required="true" placeholder="Short summary" />
                </div>
                <x-form-field name="message" type="textarea" label="Message" :rows="4" :required="true" :value="old('message')"
                              placeholder="Tell us what happened and what you expected." />
                <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Send request</button></div>
            </form>

            @if($supportRequests->isNotEmpty())
                <div class="iu-margin-top-var-space-5">
                    <h3 class="eb-card-title card-title iu-font-size-1rem">Your requests</h3>
                    <ul class="iu-list-style-none iu-padding-0 iu-margin-var-space-3-0-0">
                        @foreach($supportRequests as $req)
                            <li class="iu-padding-var-space-3-0 iu-border-top-1px-solid-var-border-color-rgba-128-128-128-15">
                                <div class="eb-cluster iu-justify-content-space-between iu-flex-wrap-wrap">
                                    <strong>{{ $req->subject }}</strong>
                                    <span class="eb-badge eb-badge-secondary">{{ ucfirst(str_replace('_', ' ', $req->status)) }}</span>
                                </div>
                                <p class="eb-help-text iu-margin-2px-0-0">{{ ucfirst($req->category) }} · {{ $req->created_at?->diffForHumans() }}</p>
                                @if($req->admin_response)
                                    <p class="iu-margin-var-space-2-0-0"><strong>Reply:</strong> {{ $req->admin_response }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        @if(!$isAdmin && !$isSystemAdmin)
            <div class="eb-panel card settings-card iu-margin-bottom-var-space-6 iu-border-color-var-danger-b91c1c">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 class="eb-card-title card-title">Close account</h2>
                        <p class="eb-card-subtitle card-subtitle">Permanently sign out and deactivate this account. Your order and ticket records are kept for the event's records, but you can no longer sign in.</p>
                    </div>
                </div>
                <form action="{{ route('settings.deactivate') }}" method="POST" class="eb-stack iu-gap-var-space-3" data-confirm="Close your account? You will be signed out immediately and cannot undo this yourself." data-confirm-title="Close account" data-confirm-text="Close my account" data-confirm-destructive>
                    @csrf
                    <x-form-field name="confirm" label="Type DELETE to confirm" placeholder="DELETE" :required="true" />
                    <div><button type="submit" class="eb-btn eb-btn-destructive">Close my account</button></div>
                </form>
            </div>
        @endif
    </section>

    @if($hostOrganizer)
        <form action="{{ route('settings.host') }}" method="POST" class="eb-stack iu-gap-var-layout-section-gap">
            @csrf
            <section id="host" class="eb-panel card eb-m-0">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 class="eb-card-title card-title">Event defaults</h2>
                        <p class="eb-card-subtitle card-subtitle">Starting values for new events from {{ $hostOrganizer->name }}. Existing events keep their own settings.</p>
                    </div>
                </div>
                <div class="eb-grid-3">
                    <x-form-field name="default_timezone" type="select" label="Time zone"
                                  :value="old('default_timezone', $hostDefaults->default_timezone ?? 'America/New_York')"
                                  :options="collect($timezones)->mapWithKeys(fn ($label, $tz) => [$tz => $label . ' (' . $tz . ')'])->all()" />
                    <x-form-field name="default_order_deadline_hours" type="number" label="Food order cutoff (hours before start)" :min="1" :max="168"
                                  :value="old('default_order_deadline_hours', $hostDefaults->default_order_deadline_hours ?? 24)" />
                    <x-form-field name="food_prep_buffer_percent" type="number" label="Food preparation buffer (%)" :min="0" :max="50"
                                  :value="old('food_prep_buffer_percent', $hostRule->food_prep_buffer_percent ?? 10)"
                                  help="Added on top of paid portions in Food to prepare." />
                </div>
                <div class="eb-grid-3">
                    <x-form-field name="max_event_capacity" type="number" label="Max event capacity" :min="1"
                                  :value="old('max_event_capacity', $hostRule->max_event_capacity)"
                                  help="Used by live-event alerts when attendance approaches capacity." />
                    <x-form-field name="max_per_item_portions" type="number" label="Max portions per menu item" :min="1"
                                  :value="old('max_per_item_portions', $hostRule->max_per_item_portions)"
                                  help="Per-item ceiling for food orders." />
                    <x-form-field name="stations" label="Service stations" placeholder="Gate A, Gate B, Food pickup"
                                  :value="old('stations', is_array($hostRule->stations ?? null) ? implode(', ', array_filter($hostRule->stations)) : $hostRule->stations)"
                                  help="Comma-separated names counted for staffing-coverage alerts." />
                </div>
                <div class="eb-grid-2">
                    {!! $toggle('enforce_anti_duplicate_redemption', 'Prevent duplicate food redemption', (bool) old('enforce_anti_duplicate_redemption', $hostRule->enforce_anti_duplicate_redemption ?? true), 'Blocks handing over the same food portion twice.') !!}
                    {!! $toggle('allow_partial_collection', 'Allow partial food collection', (bool) old('allow_partial_collection', $hostRule->allow_partial_collection ?? false), 'Let staff hand over a food order in parts.') !!}
                </div>
                <x-form-field name="default_pickup_instructions" type="textarea" label="Pickup instructions" :rows="3"
                              :value="old('default_pickup_instructions', $hostDefaults->default_pickup_instructions)"
                              help="Shown to customers on the event page and their ticket." />
            </section>

            <section id="storefront" class="eb-panel card eb-m-0">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 class="eb-card-title card-title">Public organizer page</h2>
                        <p class="eb-card-subtitle card-subtitle">Shown on <a href="{{ route('organizers.show', $hostOrganizer->slug) }}" target="_blank" rel="noopener">{{ route('organizers.show', $hostOrganizer->slug) }}</a> — your branding, bio, social links, follower count and attendee reviews. The Verified badge appears once EventBite approves your government ID.</p>
                    </div>
                </div>
                @php $hostBranding = $hostOrganizer->publicBranding(); @endphp
                <div class="eb-cluster iu-gap-var-space-3 iu-flex-wrap-wrap iu-align-items-flex-end">
                    @if($hostBranding['logo_url'])
                        <img class="iu-width-56px iu-height-56px iu-border-radius-14px iu-object-fit-cover" src="{{ $hostBranding['logo_url'] }}" alt="Current logo" width="56" height="56">
                    @endif
                    <label class="eb-form-field iu-flex-1 iu-min-width-220px">Logo (JPEG, PNG or WebP, up to 2 MB)
                        <input type="file" name="logo" form="organizer-logo-form" class="eb-input" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <button type="submit" form="organizer-logo-form" class="eb-btn eb-btn-secondary">Upload logo</button>
                    @if($hostBranding['logo_url'])
                        <button type="submit" form="organizer-logo-remove-form" class="eb-btn eb-btn-ghost">Remove logo</button>
                    @endif
                </div>
                <div class="eb-grid-2">
                    <x-form-field name="organizer_tagline" label="Tagline" placeholder="Sound system culture since 2009"
                                  :value="old('organizer_tagline', $hostBranding['tagline'])"
                                  help="One line under your name, up to 140 characters." />
                    <x-form-field name="organizer_accent" label="Brand colour" placeholder="#7c3aed"
                                  :value="old('organizer_accent', $hostBranding['accent'])"
                                  help="A hex colour such as #7c3aed, used for your page's accents." />
                </div>
                <x-form-field name="organizer_bio" type="textarea" label="About {{ $hostOrganizer->name }}" :rows="4"
                              :value="old('organizer_bio', $hostOrganizer->bio)"
                              help="A short public bio: who you are, what you throw, where you're based." />
                <div class="eb-grid-3">
                    <x-form-field name="organizer_website" label="Website" placeholder="https://…"
                                  :value="old('organizer_website', ($hostOrganizer->social_links['website'] ?? ''))" />
                    <x-form-field name="organizer_instagram" label="Instagram" placeholder="https://instagram.com/…"
                                  :value="old('organizer_instagram', ($hostOrganizer->social_links['instagram'] ?? ''))" />
                    <x-form-field name="organizer_facebook" label="Facebook" placeholder="https://facebook.com/…"
                                  :value="old('organizer_facebook', ($hostOrganizer->social_links['facebook'] ?? ''))" />
                    <x-form-field name="organizer_x" label="X (Twitter)" placeholder="https://x.com/…"
                                  :value="old('organizer_x', ($hostOrganizer->social_links['x'] ?? ''))" />
                    <x-form-field name="organizer_tiktok" label="TikTok" placeholder="https://tiktok.com/@…"
                                  :value="old('organizer_tiktok', ($hostOrganizer->social_links['tiktok'] ?? ''))" />
                    <x-form-field name="organizer_youtube" label="YouTube" placeholder="https://youtube.com/@…"
                                  :value="old('organizer_youtube', ($hostOrganizer->social_links['youtube'] ?? ''))" />
                </div>
                <p class="eb-help-text eb-m-0">Only links that start with http:// or https:// (or a plain domain) are shown publicly.</p>
            </section>

            <section id="payments" class="eb-panel card eb-m-0">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 class="eb-card-title card-title">Payments &amp; refunds</h2>
                        <p class="eb-card-subtitle card-subtitle">Configure card checkout via Stripe Connect alongside manual transfers (Zelle, Cash App, Bank) and on-site cash.</p>
                    </div>
                    <x-button variant="ghost" size="sm" :href="route('host.settlements')">Settlements &amp; payouts</x-button>
                </div>
                <div class="eb-stack">
                    @php
                        $stripeStatus = (string) ($hostOrganizer->stripe_connect_status ?? '');
                        $stripeBadge = match ($stripeStatus) {
                            'enabled' => ['class' => 'eb-badge-success', 'label' => 'Stripe Connected & Active'],
                            'restricted' => ['class' => 'eb-badge-warning', 'label' => 'Stripe Action Needed'],
                            'onboarding' => ['class' => 'eb-badge-info', 'label' => 'Stripe Onboarding Incomplete'],
                            default => ['class' => 'eb-badge-secondary', 'label' => ($stripeConfigured ?? false) ? 'Not connected' : 'Platform Stripe keys not set'],
                        };
                    @endphp
                    <div class="eb-panel eb-m-0 iu-padding-var-space-3 iu-border-1px-solid-var-color-border">
                        <div class="eb-cluster iu-justify-content-space-between iu-gap-var-space-3 iu-flex-wrap-wrap iu-align-items-center">
                            <div>
                                <div class="eb-cluster iu-gap-var-space-2 iu-align-items-center">
                                    <strong>Stripe Connect (Cards, Apple Pay &amp; Google Pay)</strong>
                                    <span class="eb-badge {{ $stripeBadge['class'] }}">{{ $stripeBadge['label'] }}</span>
                                </div>
                                <p class="eb-help-text iu-margin-4px-0-0">
                                    @if($hostOrganizer->stripe_account_id)
                                        Connected account <code>{{ $hostOrganizer->stripe_account_id }}</code> — destination charges settle straight to your bank on your payout schedule.
                                    @else
                                        Connect a Stripe Express account to accept instant debit/credit card, Apple Pay and Google Pay payments with automated settlements.
                                    @endif
                                </p>
                            </div>
                            <div class="eb-cluster iu-gap-var-space-2">
                                @if($stripeConfigured ?? false)
                                    <button type="submit" form="stripe-connect-form" class="eb-btn eb-btn-secondary eb-btn-sm">
                                        {{ $hostOrganizer->stripe_account_id ? 'Manage / refresh Stripe' : 'Connect Stripe Express' }}
                                    </button>
                                    @if($hostOrganizer->stripe_account_id)
                                        <a href="{{ route('settings.host.stripe.return') }}" class="eb-btn eb-btn-ghost eb-btn-sm">Sync status</a>
                                    @endif
                                @endif
                            </div>
                        </div>
                        @error('stripe')<p class="eb-field-error iu-margin-var-space-2-0-0">{{ $message }}</p>@enderror
                        <div class="iu-margin-top-var-space-3">
                            {!! $toggle('enable_card', 'Accept debit/credit cards, Apple Pay & Google Pay (Stripe)', (bool) old('enable_card', $hostPolicy->enable_card ?? false), 'Offered automatically on events once Stripe is configured and enabled.') !!}
                        </div>
                    </div>
                    {!! $toggle('enable_cash', 'Accept cash at the event', (bool) old('enable_cash', $hostPolicy->enable_cash ?? true)) !!}
                    {!! $toggle('enable_zelle', 'Accept Zelle payments (USD food & ticket orders)', (bool) old('enable_zelle', $hostPolicy->enable_zelle || filled($hostPolicy->zelle_handle) || filled($hostPolicy->zelle_instructions))) !!}
                    {!! $toggle('enable_cashapp', 'Accept Cash App transfers (USD food & ticket orders)', (bool) old('enable_cashapp', $hostPolicy->enable_cashapp || filled($hostPolicy->cashapp_handle) || filled($hostPolicy->cash_app_instructions))) !!}
                    <div class="eb-grid-2">
                        <x-form-field name="cashapp_handle" label="Cash App $Cashtag" placeholder="$YourCashtag"
                                      :value="old('cashapp_handle', $hostPolicy->cashapp_handle)"
                                      help="Where buyers send Cash App payments. Shown on checkout and their ticket." />
                        <x-form-field name="zelle_handle" label="Zelle email or phone" placeholder="payments@yourorg.example"
                                      :value="old('zelle_handle', $hostPolicy->zelle_handle)"
                                      help="The email or U.S. phone number registered with Zelle." />
                    </div>
                    <div class="eb-grid-3">
                        <x-form-field name="zelle_instructions" type="textarea" label="Zelle instructions (optional)" :rows="3"
                                      :value="old('zelle_instructions', $hostPolicy->zelle_instructions)" placeholder="e.g. Put your order number in the memo." />
                        <x-form-field name="cash_app_instructions" type="textarea" label="Cash App instructions (optional)" :rows="3"
                                      :value="old('cash_app_instructions', $hostPolicy->cash_app_instructions)" placeholder="e.g. Put your order number in the message." />
                        <x-form-field name="bank_transfer_instructions" type="textarea" label="Bank transfer instructions" :rows="3"
                                      :value="old('bank_transfer_instructions', $hostPolicy->bank_transfer_instructions)" />
                    </div>
                    <div class="eb-grid-2">
                        {!! $toggle('require_transfer_reference', 'Require a transfer reference', (bool) old('require_transfer_reference', $hostPolicy->require_transfer_reference ?? true), 'Customers must enter the confirmation number from their app or bank.') !!}
                        {!! $toggle('require_sender_name', 'Require the sender\'s name', (bool) old('require_sender_name', $hostPolicy->require_sender_name ?? false)) !!}
                    </div>
                    <div class="eb-grid-2">
                        <x-form-field name="refund_policy_deadline_hours" type="number" label="Refund requests close (hours before start)" :min="0" :max="168"
                                      :value="old('refund_policy_deadline_hours', $hostPolicy->refund_policy_deadline_hours)" />
                        <x-form-field name="refund_policy_notes" type="textarea" label="Refund policy" :rows="3"
                                      :value="old('refund_policy_notes', $hostPolicy->refund_policy_notes)"
                                      help="Shown on every event page. Avoid promising provider refunds; EventBite only records completed manual refunds." />
                        <label class="eb-form-field">Refund handling
                            <select name="refund_policy_mode" class="eb-input">
                                @foreach(['manual_full_only' => 'Full manual refunds only', 'manual_full_and_partial' => 'Full or partial manual refunds', 'non_refundable' => 'No refunds'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('refund_policy_mode', $hostPolicy->refund_policy_mode ?? 'manual_full_and_partial') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <x-form-field name="food_order_cancellation_deadline_hours" type="number" label="Food cancellation requests close (hours before event)" :min="0" :max="720"
                                      :value="old('food_order_cancellation_deadline_hours', $hostPolicy->food_order_cancellation_deadline_hours ?? 24)" />
                        <x-form-field name="food_order_modification_deadline_hours" type="number" label="Food modification requests close (hours before event)" :min="0" :max="720"
                                      :value="old('food_order_modification_deadline_hours', $hostPolicy->food_order_modification_deadline_hours ?? 24)"
                                      help="Customers can adjust food quantities, pickup windows and dietary notes on their ticket page until this cutoff, before kitchen preparation begins." />
                    </div>
                    <div class="eb-grid-3">
                        <label class="eb-form-field">Host cancellation
                            <select name="host_cancellation_policy" class="eb-input">
                                @foreach(['contact_organizer' => 'Contact organizer; no automatic refund', 'manual_refund_if_supported' => 'Manual refund if supported payment method'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('host_cancellation_policy', $hostPolicy->host_cancellation_policy ?? 'contact_organizer') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="eb-form-field">Postponement / rescheduling
                            <select name="postponement_policy" class="eb-input">
                                @foreach(['tickets_valid_for_new_date' => 'Existing tickets remain valid for the new date', 'contact_organizer' => 'Contact organizer for next steps'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('postponement_policy', $hostPolicy->postponement_policy ?? 'tickets_valid_for_new_date') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="eb-form-field">Weather cancellation
                            <select name="weather_cancellation_policy" class="eb-input">
                                @foreach(['contact_organizer' => 'Contact organizer; no automatic refund', 'reschedule_tickets_valid' => 'Reschedule; existing tickets remain valid', 'manual_refund_if_supported' => 'Manual refund if supported payment method'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('weather_cancellation_policy', $hostPolicy->weather_cancellation_policy ?? 'contact_organizer') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                </div>
                <div class="eb-cluster iu-justify-content-flex-end iu-margin-top-var-space-6">
                    <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Save event and payment settings</button>
                </div>
            </section>
        </form>
        {{-- Logo & Stripe forms sit outside the settings form (forms cannot nest); their controls point here with form="…". --}}
        <form id="organizer-logo-form" action="{{ route('settings.host.logo.upload') }}" method="POST" enctype="multipart/form-data">
            @csrf
        </form>
        <form id="organizer-logo-remove-form" action="{{ route('settings.host.logo.remove') }}" method="POST">
            @csrf @method('DELETE')
        </form>
        <form id="stripe-connect-form" action="{{ route('settings.host.stripe.connect') }}" method="POST">
            @csrf
        </form>

        <section id="team" class="eb-panel card eb-m-0" aria-labelledby="team-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="team-heading" class="eb-card-title card-title">Team &amp; co-hosts ({{ $hostOrganizer->name }})</h2>
                    <p class="eb-card-subtitle card-subtitle">Grant persistent organizer workspace access to co-hosts, supervisors, finance verifiers or kitchen leads. For single-shift temporary workers, use Staff Claim Codes inside each event.</p>
                </div>
            </div>
            @error('team_email')<p class="eb-field-error iu-margin-bottom-var-space-3">{{ $message }}</p>@enderror

            <form action="{{ route('settings.host.team.store') }}" method="POST" class="eb-stack iu-gap-var-space-3 iu-margin-bottom-var-space-5">
                @csrf
                <div class="eb-grid-3">
                    <x-form-field name="email" type="email" label="Teammate's EventBite email" :required="true" placeholder="cohost@example.com" />
                    <label class="eb-form-field">Workspace role
                        <select name="role" class="eb-input" required>
                            @foreach(\App\Http\Controllers\OrganizerTeamController::assignableRoles() as $roleValue => $roleLabel)
                                <option value="{{ $roleValue }}">{{ $roleLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-form-field name="station_assignment" label="Default station (optional)" placeholder="e.g. VIP Gate, Grill Station A" />
                </div>
                <div>
                    <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm" data-prevent-double-submit="true">Add team member</button>
                </div>
            </form>

            <x-data-table caption="Organizer team members" :columns="['Member', 'Role', 'Default station', 'Status', '']">
                @forelse(($teamMembers ?? collect()) as $member)
                    <tr>
                        <td>
                            <strong>{{ $member->user?->name ?? 'Unknown' }}</strong>
                            <div class="eb-help-text">{{ $member->user?->email ?? '—' }}</div>
                        </td>
                        <td>
                            <form action="{{ route('settings.host.team.update', $member->id) }}" method="POST" class="eb-cluster iu-gap-var-space-2 iu-align-items-center iu-margin-0">
                                @csrf @method('PATCH')
                                <select name="role" class="eb-input iu-min-width-190px iu-padding-4px-8px iu-font-size-0-85rem" aria-label="Role for {{ $member->user?->name }}">
                                    @foreach(\App\Http\Controllers\OrganizerTeamController::assignableRoles() as $roleValue => $roleLabel)
                                        <option value="{{ $roleValue }}" @selected($member->role?->value === $roleValue)>{{ $roleLabel }}</option>
                                    @endforeach
                                </select>
                                <input type="hidden" name="station_assignment" value="{{ $member->station_assignment }}">
                                <input type="hidden" name="is_active" value="{{ $member->is_active ? '1' : '0' }}">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Save</button>
                            </form>
                        </td>
                        <td class="eb-help-text">{{ in_array($member->station_assignment, [null, '', \App\Http\Controllers\OrganizerTeamController::ALL_STATIONS], true) ? 'All stations' : $member->station_assignment }}</td>
                        <td>
                            <span class="eb-badge {{ $member->is_active ? 'eb-badge-success' : 'eb-badge-secondary' }}">
                                {{ $member->is_active ? 'Active' : 'Paused' }}
                            </span>
                        </td>
                        <td class="eb-cluster iu-gap-var-space-2 iu-flex-wrap-nowrap">
                            <form class="iu-margin-0" action="{{ route('settings.host.team.update', $member->id) }}" method="POST">
                                @csrf @method('PATCH')
                                <input type="hidden" name="role" value="{{ $member->role?->value }}">
                                <input type="hidden" name="station_assignment" value="{{ $member->station_assignment }}">
                                <input type="hidden" name="is_active" value="{{ $member->is_active ? '0' : '1' }}">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">{{ $member->is_active ? 'Pause' : 'Resume' }}</button>
                            </form>
                            <form class="iu-margin-0" action="{{ route('settings.host.team.destroy', $member->id) }}" method="POST" data-confirm="Remove {{ $member->user?->email ?? 'this member' }} from {{ $hostOrganizer->name }}?" data-confirm-destructive>
                                @csrf @method('DELETE')
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="eb-help-text">No team members found.</td></tr>
                @endforelse
            </x-data-table>
        </section>
    @endif

    @if($canManageIntegrations ?? false)
        <section id="developers" class="eb-panel card eb-m-0" aria-labelledby="developers-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="developers-heading" class="eb-card-title card-title">Developers</h2>
                    <p class="eb-card-subtitle card-subtitle">Connect your own systems: read your events, orders and attendees with an API key, and get signed webhooks the moment orders are paid, refunded or scanned in.</p>
                </div>
            </div>

            <h3 class="eb-text-section-title iu-margin-0-0-var-space-2">REST API keys</h3>
            @if(session('api_key_token'))
                <x-alert type="success" title="Your new API key (shown once)">
                    <input class="eb-input" readonly value="{{ session('api_key_token') }}" data-csp-click="select" aria-label="New API key">
                    <p class="eb-help-text eb-m-0">Send it as <code>Authorization: Bearer &lt;key&gt;</code> to <code>{{ url('/api/organizer/v1/events') }}</code>.</p>
                </x-alert>
            @endif
            @error('api_key')<p class="eb-field-error">{{ $message }}</p>@enderror
            <x-data-table caption="API keys">
                <x-slot:head><tr><th scope="col">Name</th><th scope="col">Key</th><th scope="col">Last used</th><th scope="col"><span class="eb-sr-only">Actions</span></th></tr></x-slot:head>
                @forelse($apiKeys as $apiKey)
                    <tr>
                        <td>{{ $apiKey->name }}</td>
                        <td><code>{{ $apiKey->prefix }}…</code></td>
                        <td>{{ $apiKey->revoked_at ? 'Revoked' : ($apiKey->last_used_at?->diffForHumans() ?? 'Never') }}</td>
                        <td>
                            @unless($apiKey->revoked_at)
                                <form method="POST" action="{{ route('settings.host.api-keys.revoke', $apiKey->id) }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm" data-confirm="Revoke this key? Anything using it stops working.">Revoke</button>
                                </form>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="eb-help-text">No API keys yet.</td></tr>
                @endforelse
            </x-data-table>
            <form method="POST" action="{{ route('settings.host.api-keys.store') }}" class="eb-cluster iu-margin-var-space-3-0-var-space-5 iu-align-items-flex-end">
                @csrf
                <div class="eb-form-group eb-m-0">
                    <label class="eb-label" for="api-key-name">Key name</label>
                    <input class="eb-input" id="api-key-name" name="name" required maxlength="80" placeholder="e.g. CRM sync">
                </div>
                <button type="submit" class="eb-btn eb-btn-secondary">Create API key</button>
            </form>

            <h3 class="eb-text-section-title iu-margin-0-0-var-space-2">Webhooks</h3>
            @if(session('webhook_secret'))
                <x-alert type="success" title="Signing secret (shown once)">
                    <input class="eb-input" readonly value="{{ session('webhook_secret') }}" data-csp-click="select" aria-label="Webhook signing secret">
                    <p class="eb-help-text eb-m-0">Verify each request: <code>X-EventBite-Signature: t=…,v1=…</code> is the HMAC-SHA256 of <code>t.body</code> with this secret.</p>
                </x-alert>
            @endif
            @php $webhookEvents = \App\Services\Integrations\OrganizerWebhookService::EVENTS; @endphp
            @foreach($webhooks as $webhook)
                <div class="eb-card iu-padding-var-space-3 iu-margin-bottom-var-space-3">
                    <div class="eb-cluster iu-justify-content-space-between">
                        <div>
                            <strong class="iu-word-break-break-all">{{ $webhook->url }}</strong>
                            <p class="eb-help-text eb-m-0">{{ implode(', ', $webhook->events) }} · {{ $webhook->is_active ? 'On' : 'Switched off after repeated failures' }}</p>
                        </div>
                        <div class="eb-cluster">
                            <form method="POST" action="{{ route('settings.host.webhooks.ping', $webhook->id) }}">
                                @csrf
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Send test</button>
                            </form>
                            <form method="POST" action="{{ route('settings.host.webhooks.destroy', $webhook->id) }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm" data-confirm="Remove this webhook endpoint?">Remove</button>
                            </form>
                        </div>
                    </div>
                    @if($webhook->deliveries->isNotEmpty())
                        <ul class="eb-help-text iu-margin-var-space-2-0-0 iu-padding-left-1-2em">
                            @foreach($webhook->deliveries as $delivery)
                                <li>{{ $delivery->created_at->diffForHumans() }} · {{ $delivery->event_type }} · {{ ucfirst($delivery->status) }}@if($delivery->response_status) (HTTP {{ $delivery->response_status }})@endif @if($delivery->error && $delivery->status !== 'delivered')— {{ $delivery->error }}@endif</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
            <form method="POST" action="{{ route('settings.host.webhooks.store') }}" class="eb-stack iu-gap-var-space-2">
                @csrf
                <div class="eb-form-group eb-m-0">
                    <label class="eb-label" for="webhook-url">Endpoint URL (https)</label>
                    <input class="eb-input" type="url" id="webhook-url" name="url" required maxlength="500" value="{{ old('url') }}" placeholder="https://example.com/eventbite/webhooks">
                    @error('webhook_url')<p class="eb-field-error">{{ $message }}</p>@enderror
                    @error('url')<p class="eb-field-error">{{ $message }}</p>@enderror
                </div>
                <fieldset class="eb-m-0 iu-border-0 iu-padding-0">
                    <legend class="eb-label">Send these events</legend>
                    @foreach($webhookEvents as $type => $label)
                        <label class="eb-cluster iu-gap-var-space-2"><input type="checkbox" name="events[]" value="{{ $type }}" @checked(in_array($type, old('events', array_keys($webhookEvents)), true))> <span><code>{{ $type }}</code> — {{ $label }}</span></label>
                    @endforeach
                    @error('events')<p class="eb-field-error">{{ $message }}</p>@enderror
                </fieldset>
                <div><button type="submit" class="eb-btn eb-btn-secondary">Add webhook</button></div>
            </form>
        </section>
    @endif

    @if($isAdmin || $isSystemAdmin)
        <section id="access" class="eb-panel card eb-m-0">
            <div class="eb-card-header card-header">
                <div>
                    <h2 class="eb-card-title card-title">Administration access</h2>
                    <p class="eb-card-subtitle card-subtitle">
                        {{ $isSystemAdmin ? 'You have full platform access. Platform-wide settings, fees, locations and roles are managed in the admin console.' : 'What a system administrator has allowed you to do. Ask them to change it.' }}
                    </p>
                </div>
            </div>
            @if(!$isSystemAdmin && isset($settings['admin_scope']))
                <ul class="eb-grid-2 iu-list-style-none iu-padding-0 iu-margin-0-0-var-space-4">
                    @foreach(['can_manage_events' => 'Manage events', 'can_moderate_content' => 'Moderate content', 'can_support_orders' => 'Support orders', 'can_view_payments' => 'View payments', 'can_view_reports' => 'View reports', 'can_access_audit_logs' => 'View audit logs'] as $key => $label)
                        <li class="eb-cluster"><span class="eb-badge {{ $settings['admin_scope'][$key] ? 'eb-badge-success' : '' }}">{{ $settings['admin_scope'][$key] ? 'Allowed' : 'Not allowed' }}</span> {{ $label }}</li>
                    @endforeach
                </ul>
            @endif
            @can(\App\Support\AdminAuthorization::ACCESS)
                <x-button variant="secondary" icon="shield" :href="$isSystemAdmin ? route('admin.console.settings.edit') : route('admin.console.overview')">Open the admin console</x-button>
            @endcan
        </section>
    @endif
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function () {
    var input = document.querySelector('input[name="avatar_url"]');
    var preview = document.getElementById('profile-avatar-preview');
    if (!input || !preview) return;
    input.addEventListener('input', function () {
        var url = input.value.trim();
        var img = document.getElementById('profile-avatar-img');
        if (url) {
            if (!img) {
                img = document.createElement('img');
                img.id = 'profile-avatar-img';
                img.alt = '';
                img.style.cssText = 'width:100%;height:100%;object-fit:cover;border-radius:inherit;display:block;';
                preview.innerHTML = '';
                preview.appendChild(img);
            }
            img.src = url;
        } else {
            var initial = document.getElementById('profile-avatar-initial');
            if (!initial) {
                initial = document.createElement('span');
                initial.id = 'profile-avatar-initial';
                initial.textContent = '{{ strtoupper(mb_substr($user->name, 0, 1)) }}';
            }
            preview.innerHTML = '';
            preview.appendChild(initial);
        }
    });
});

document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('registerPasskeyBtn');
    var controls = document.getElementById('registerPasskeyControls');
    var nameInput = document.getElementById('passkey-device-name');
    var errEl = document.getElementById('registerPasskeyError');
    if (!btn || !controls) return;
    if (!window.PublicKeyCredential || !navigator.credentials) {
        btn.disabled = true;
        btn.textContent = 'Passkeys not supported in this browser';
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
        btn.disabled = true;

        fetch(btn.dataset.optionsUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf
            }
        })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('Could not start passkey setup.')); })
        .then(function (pubKey) {
            pubKey.challenge = b64urlToBuf(pubKey.challenge);
            pubKey.user.id = b64urlToBuf(pubKey.user.id);
            if (Array.isArray(pubKey.excludeCredentials)) {
                pubKey.excludeCredentials = pubKey.excludeCredentials.map(function (c) {
                    return Object.assign({}, c, { id: b64urlToBuf(c.id) });
                });
            }
            return navigator.credentials.create({ publicKey: pubKey });
        })
        .then(function (cred) {
            if (!cred) throw new Error('Passkey creation was cancelled.');
            var payload = {
                credential_id: bufToB64url(cred.rawId),
                client_data_json: bufToB64url(cred.response.clientDataJSON),
                attestation_object: bufToB64url(cred.response.attestationObject),
                name: (nameInput?.value || '').trim() || null,
                transports: typeof cred.response.getTransports === 'function' ? cred.response.getTransports() : null
            };
            if (typeof cred.response.getPublicKey === 'function' && cred.response.getPublicKey()) {
                payload.public_key_spki = bufToB64url(cred.response.getPublicKey());
            }
            if (typeof cred.response.getAuthenticatorData === 'function' && cred.response.getAuthenticatorData()) {
                payload.authenticator_data = bufToB64url(cred.response.getAuthenticatorData());
            }
            if (typeof cred.response.getPublicKeyAlgorithm === 'function') {
                payload.algorithm = cred.response.getPublicKeyAlgorithm();
            }
            return fetch(btn.dataset.storeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                body: JSON.stringify(payload)
            });
        })
        .then(function (r) { return r.json().then(function (body) { return { ok: r.ok, body: body }; }); })
        .then(function (res) {
            if (!res.ok) throw new Error(res.body.error || 'Could not save passkey.');
            window.location.reload();
        })
        .catch(function (err) {
            if (err && err.name === 'NotAllowedError') {
                showErr('Passkey setup was cancelled.');
            } else {
                showErr((err && err.message) || 'Could not register passkey.');
            }
        })
        .finally(function () { btn.disabled = false; });
    });
});
</script>
@endpush
