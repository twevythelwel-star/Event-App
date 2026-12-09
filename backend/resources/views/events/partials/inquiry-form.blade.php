{{-- Pre-purchase "Contact the organizer" relay. Posts to events.inquiries.store;
     the honeypot field silently drops bot submissions. --}}
@php $inquirySent = session('status') && str_contains((string) session('status'), 'question has been sent'); @endphp
<div class="eb-card eb-checkout-body" id="ask-the-organizer" style="margin-top: var(--space-3);">
    <h3 class="eb-text-section-title" style="margin: 0 0 4px;">Ask the organizer</h3>
    <p class="eb-help-text" style="margin: 0 0 var(--space-3);">Have a question before you buy? Send it straight to {{ $event->organizer_name ?? 'the host' }} — they reply to your email.</p>
    @if($inquirySent)
        <p class="eb-help-text" style="color: var(--color-success-text);">{{ session('status') }}</p>
    @else
        <form method="POST" action="{{ route('events.inquiries.store', $event) }}" class="eb-stack" style="gap: var(--space-2);">
            @csrf
            {{-- Honeypot: hidden from people, tempting to bots --}}
            <input type="text" name="website_confirm" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;">
            <div class="eb-grid-2">
                <x-form-field name="sender_name" label="Your name" :value="old('sender_name', auth()->user()?->name)" :required="true" />
                <x-form-field name="sender_email" type="email" label="Your email" :value="old('sender_email', auth()->user()?->email)" :required="true" />
            </div>
            <x-form-field name="subject" label="Subject" :value="old('subject')" :required="true" placeholder="e.g. Group discount?" />
            <x-form-field name="message" type="textarea" label="Message" :value="old('message')" :required="true" :rows="3" placeholder="Ask about tickets, food, accessibility…" />
            <div><button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Send question</button></div>
        </form>
        @error('sender_name')<p class="eb-help-text" style="color: var(--color-error-text);">{{ $message }}</p>@enderror
        @error('sender_email')<p class="eb-help-text" style="color: var(--color-error-text);">{{ $message }}</p>@enderror
        @error('subject')<p class="eb-help-text" style="color: var(--color-error-text);">{{ $message }}</p>@enderror
        @error('message')<p class="eb-help-text" style="color: var(--color-error-text);">{{ $message }}</p>@enderror
    @endif
</div>
