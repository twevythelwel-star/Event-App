<x-studio-section section="branding" title="Event Branding" subtitle="Upload flyers, cover images, gallery photos, and logos.">
    <x-slot:status><span id="branding-status" class="section-status incomplete iu-margin-left-auto">In progress</span></x-slot:status>

    <!-- Main Flyer -->
    @include('events.partials.flyer-fieldset')

    <!-- Recommended Dimensions -->
    <div class="eb-inline-note eb-mt-4">
        <span>✦</span>
        <div>
            <p><strong>Recommended dimensions for different contexts:</strong></p>
            <ul class="iu-margin-var-space-2-0 iu-padding-left-var-space-4">
                <li><strong>Event discovery cards:</strong> 800 × 600 (4:3) or 1200 × 630 (1.91:1 for social)</li>
                <li><strong>Event detail page:</strong> 1600 × 900 (16:9) or 1200 × 800 (3:2)</li>
                <li><strong>Social sharing:</strong> 1200 × 630 (1.91:1) for Facebook, 1080 × 1080 (1:1) for Instagram</li>
                <li><strong>Mobile event display:</strong> 800 × 1200 (2:3) or 600 × 900 (3:4)</li>
            </ul>
        </div>
    </div>

    <!-- Device Preview -->
    <div class="iu-margin-top-var-space-4 iu-padding-var-space-4 iu-background-var-color-background-secondary iu-border-radius-var-radius-md">
        <h3 class="eb-text-label eb-mb-3">Event Page Preview</h3>
        <div class="iu-display-flex iu-gap-var-space-3 iu-margin-bottom-var-space-3">
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="desktop">Desktop</button>
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="tablet">Tablet</button>
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="mobile">Mobile</button>
        </div>
        <div class="iu-border-1px-solid-var-color-border-strong iu-border-radius-var-radius-md iu-overflow-hidden iu-background-var-color-surface iu-background-image-var-gradient-surface-3d iu-box-shadow-var-shadow-card iu-transition-width-0-3s-ease-height-0-3s-ease" id="event-preview-container">
            <div class="iu-width-100 iu-padding-var-space-4" id="event-preview-desktop">
                <img class="iu-width-100 iu-max-height-400px iu-object-fit-contain iu-border-radius-var-radius-md" id="preview-flyer-desktop" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Desktop preview">
                <h2 class="eb-mt-3">{{ $e?->title ?? 'Event Title' }}</h2>
                <p class="iu-color-var-color-text-secondary">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
            <div class="iu-width-100 iu-padding-var-space-3 iu-display-none" id="event-preview-tablet">
                <img class="iu-width-100 iu-max-height-300px iu-object-fit-contain iu-border-radius-var-radius-md" id="preview-flyer-tablet" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Tablet preview">
                <h2 class="iu-margin-top-var-space-2 iu-font-size-1-5rem">{{ $e?->title ?? 'Event Title' }}</h2>
                <p class="iu-color-var-color-text-secondary">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
            <div class="iu-width-100 iu-padding-var-space-2 iu-display-none" id="event-preview-mobile">
                <img class="iu-width-100 iu-max-height-200px iu-object-fit-contain iu-border-radius-var-radius-md" id="preview-flyer-mobile" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Mobile preview">
                <h2 class="iu-margin-top-var-space-2 iu-font-size-1-25rem">{{ $e?->title ?? 'Event Title' }}</h2>
                <p class="iu-color-var-color-text-secondary iu-font-size-0-875rem">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
        </div>
    </div>
</x-studio-section>
