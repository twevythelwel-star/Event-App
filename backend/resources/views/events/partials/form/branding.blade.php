<x-studio-section section="branding" title="Event Branding" subtitle="Upload flyers, cover images, gallery photos, and logos.">
    <x-slot:status><span id="branding-status" class="section-status incomplete" style="margin-left: auto;">In progress</span></x-slot:status>

    <!-- Main Flyer -->
    @include('events.partials.flyer-fieldset')

    <!-- Recommended Dimensions -->
    <div class="eb-inline-note eb-mt-4">
        <span>✦</span>
        <div>
            <p><strong>Recommended dimensions for different contexts:</strong></p>
            <ul style="margin: var(--space-2) 0; padding-left: var(--space-4);">
                <li><strong>Event discovery cards:</strong> 800 × 600 (4:3) or 1200 × 630 (1.91:1 for social)</li>
                <li><strong>Event detail page:</strong> 1600 × 900 (16:9) or 1200 × 800 (3:2)</li>
                <li><strong>Social sharing:</strong> 1200 × 630 (1.91:1) for Facebook, 1080 × 1080 (1:1) for Instagram</li>
                <li><strong>Mobile event display:</strong> 800 × 1200 (2:3) or 600 × 900 (3:4)</li>
            </ul>
        </div>
    </div>

    <!-- Device Preview -->
    <div style="margin-top: var(--space-4); padding: var(--space-4); background: var(--color-background-secondary); border-radius: var(--radius-md);">
        <h3 class="eb-text-label eb-mb-3">Event Page Preview</h3>
        <div style="display: flex; gap: var(--space-3); margin-bottom: var(--space-3);">
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="desktop">Desktop</button>
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="tablet">Tablet</button>
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-preview-device="mobile">Mobile</button>
        </div>
        <div id="event-preview-container" style="border: 1px solid var(--color-border-strong); border-radius: var(--radius-md); overflow: hidden; background: var(--color-surface); background-image: var(--gradient-surface-3d); box-shadow: var(--shadow-card); transition: width 0.3s ease, height 0.3s ease;">
            <div id="event-preview-desktop" style="width: 100%; padding: var(--space-4);">
                <img id="preview-flyer-desktop" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Desktop preview" style="width: 100%; max-height: 400px; object-fit: contain; border-radius: var(--radius-md);">
                <h2 class="eb-mt-3">{{ $e?->title ?? 'Event Title' }}</h2>
                <p style="color: var(--color-text-secondary);">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
            <div id="event-preview-tablet" style="width: 100%; padding: var(--space-3); display: none;">
                <img id="preview-flyer-tablet" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Tablet preview" style="width: 100%; max-height: 300px; object-fit: contain; border-radius: var(--radius-md);">
                <h2 style="margin-top: var(--space-2); font-size: 1.5rem;">{{ $e?->title ?? 'Event Title' }}</h2>
                <p style="color: var(--color-text-secondary);">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
            <div id="event-preview-mobile" style="width: 100%; padding: var(--space-2); display: none;">
                <img id="preview-flyer-mobile" src="{{ $e?->flyer_path ? $e->display_image_url : '/images/event-placeholder.svg' }}" alt="Mobile preview" style="width: 100%; max-height: 200px; object-fit: contain; border-radius: var(--radius-md);">
                <h2 style="margin-top: var(--space-2); font-size: 1.25rem;">{{ $e?->title ?? 'Event Title' }}</h2>
                <p style="color: var(--color-text-secondary); font-size: 0.875rem;">{{ $e?->date_str ?? 'Saturday, August 15, 2027' }} · {{ $e?->time_str ?? '4:00 PM – 10:00 PM' }}</p>
            </div>
        </div>
    </div>
</x-studio-section>
