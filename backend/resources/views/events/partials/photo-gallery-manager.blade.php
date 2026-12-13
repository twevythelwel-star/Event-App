{{--
    The host's event photo gallery: add photos (with alt text and a focal point), see each one as guests will, change
    its details, or remove it. Photos an administrator hid stay listed here, marked, so the host knows why guests do
    not see them. Each form is separate from the main event form.
--}}
@php
    $kinds = \App\Models\EventMedia::HOST_PHOTO_KINDS;
    $gallery = $event->mediaItems()->whereIn('media_type', array_keys($kinds))->orderByRaw("case media_type when 'cover' then 0 when 'gallery' then 1 else 2 end")->orderBy('sort_order')->get();
    $counts = $gallery->countBy('media_type');
    $open = collect($kinds)->filter(fn ($k, $type) => $type === 'cover' || ($counts[$type] ?? 0) < $k['limit']);
@endphp
<section class="eb-panel card eb-m-0" id="event-photos" aria-labelledby="event-photos-heading">
    <div class="eb-card-header card-header"><div>
        <h2 id="event-photos-heading" class="eb-card-title card-title">Event photos ({{ $counts['gallery'] ?? 0 }} of {{ $kinds['gallery']['limit'] }})</h2>
        <p class="eb-card-subtitle card-subtitle">Real photos of this event, its venue or past editions: a main photo (the event's picture until you upload a flyer), up to 12 gallery photos and up to 8 venue photos. Guests see them on the event page. Your original files are kept; the site shows resized copies.</p>
    </div></div>

    @if($gallery->isNotEmpty())
        <ul class="eb-photo-manager">
            @foreach($gallery as $media)
                <li class="eb-photo-manager-item">
                    <div class="eb-photo-manager-frame">
                        <x-responsive-image :image="$media->responsiveImage()" :alt="$media->alt_text" sizes="220px" />
                        @if($media->isHidden())
                            <span class="eb-badge eb-badge-error eb-photo-manager-flag">Hidden by an administrator</span>
                        @elseif($media->isPending())
                            <span class="eb-badge eb-badge-warning eb-photo-manager-flag">Awaiting your approval</span>
                        @endif
                    </div>
                    <span class="eb-badge {{ $media->media_type === 'cover' ? 'eb-badge-purple' : '' }} iu-align-self-flex-start">{{ $media->media_type === 'cover' ? 'Main photo' : ($media->media_type === 'venue' ? 'Venue photo' : 'Gallery photo') }}</span>
                    @if($media->isHidden() && $media->moderation_note)
                        <p class="eb-help-text eb-m-0">Reason: {{ $media->moderation_note }}</p>
                    @endif
                    @if($media->isPending())
                        <p class="eb-help-text eb-m-0">This photo was added for your event. Guests cannot see it until you approve it.</p>
                        <div class="eb-cluster">
                            <form method="POST" action="{{ route('events.photos.review', [$event->id, $media->id]) }}">
                                @csrf
                                <input type="hidden" name="decision" value="approve">
                                <button type="submit" class="eb-btn eb-btn-primary eb-btn-sm">Approve</button>
                            </form>
                            <form method="POST" action="{{ route('events.photos.review', [$event->id, $media->id]) }}"
                                  data-confirm="Reject this photo? It and every resized copy are deleted.">
                                @csrf
                                <input type="hidden" name="decision" value="reject">
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Reject</button>
                            </form>
                        </div>
                    @else
                    <form method="POST" action="{{ route('events.photos.update', [$event->id, $media->id]) }}" class="eb-stack iu-gap-var-space-2">
                        @csrf
                        @method('PATCH')
                        <label class="eb-label" for="photo-alt-{{ $media->id }}">Alt text</label>
                        <input id="photo-alt-{{ $media->id }}" name="alt_text" class="eb-input" value="{{ $media->alt_text }}" required minlength="2" maxlength="250">
                        <div class="eb-grid-2">
                            <label class="eb-help-text">Focus left–right <input type="range" name="position_x" min="0" max="100" value="{{ (int) $media->position_x }}" aria-label="Focus left to right, percent" data-photo-focus="x"></label>
                            <label class="eb-help-text">Focus top–bottom <input type="range" name="position_y" min="0" max="100" value="{{ (int) $media->position_y }}" aria-label="Focus top to bottom, percent" data-photo-focus="y"></label>
                        </div>
                        <div class="eb-cluster">
                            <button type="submit" class="eb-btn eb-btn-secondary eb-btn-sm">Save details</button>
                            <button type="submit" form="remove-photo-{{ $media->id }}" class="eb-btn eb-btn-ghost eb-btn-sm">Remove</button>
                        </div>
                    </form>
                    <form id="remove-photo-{{ $media->id }}" method="POST" action="{{ route('events.photos.destroy', [$event->id, $media->id]) }}"
                          data-confirm="Remove this photo? The original and every resized copy are deleted." hidden>
                        @csrf
                        @method('DELETE')
                    </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <x-empty-state title="No photos yet" description="Add photos of the venue, the food or past editions so guests know what to expect." illustration="events" />
    @endif

    @if($open->isNotEmpty())
        <form method="POST" action="{{ route('events.photos.store', $event->id) }}" enctype="multipart/form-data" class="eb-stack eb-photo-upload iu-gap-var-space-3" data-photo-upload>
            @csrf
            <h3 class="eb-text-label eb-m-0">Add a photo</h3>
            <div class="eb-grid-2 iu-align-items-start">
                <div class="eb-stack iu-gap-var-space-2">
                    <label for="gallery-kind" class="eb-label">Kind of photo</label>
                    <select id="gallery-kind" name="kind" class="eb-input">
                        @foreach($open as $type => $k)
                            <option value="{{ $type }}" @selected(old('kind', 'gallery') === $type)>{{ $k['label'] }}{{ $type === 'cover' && ($counts['cover'] ?? 0) > 0 ? ' (replaces the current one)' : '' }}</option>
                        @endforeach
                    </select>
                    <label for="gallery-photo" class="eb-label">Photo</label>
                    <input type="file" id="gallery-photo" name="photo" accept="image/jpeg,image/png,image/webp" class="eb-input" required>
                    @error('photo')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
                    <p class="eb-help-text" data-photo-check role="status" aria-live="polite">JPG, PNG or WebP, up to 5 MB, at least 200 × 200 pixels.</p>
                    <label for="gallery-alt" class="eb-label">Alt text</label>
                    <input type="text" id="gallery-alt" name="alt_text" class="eb-input" required minlength="2" maxlength="250" value="{{ old('alt_text') }}" placeholder="e.g. Guests at the long tables by the harbour">
                    @error('alt_text')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
                    <input type="hidden" name="position_x" value="50" data-photo-focus-x>
                    <input type="hidden" name="position_y" value="50" data-photo-focus-y>
                </div>
                <div>
                    <div class="eb-focal-frame iu-aspect-ratio-4-3" hidden data-photo-preview-frame>
                        <img class="iu-cursor-crosshair" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="Preview of the photo to add" data-photo-preview>
                    </div>
                    <p class="eb-help-text" hidden data-photo-preview-help>Click the photo to choose what stays in view when it is cropped.</p>
                </div>
            </div>
            <div><button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Add photo</button></div>
        </form>
    @endif
</section>

<script nonce="{{ $cspNonce ?? '' }}">
    document.addEventListener('DOMContentLoaded', function () {
        // Existing photos: the focus sliders move the photo in its frame as you drag.
        document.querySelectorAll('.eb-photo-manager-item').forEach(function (item) {
            const img = item.querySelector('.eb-photo-manager-frame img');
            const x = item.querySelector('[data-photo-focus="x"]');
            const y = item.querySelector('[data-photo-focus="y"]');
            const move = () => { if (img) img.style.objectPosition = x.value + '% ' + y.value + '%'; };
            x.addEventListener('input', move);
            y.addEventListener('input', move);
        });

        // A new photo: preview it, check its size, and click to set its focal point (the server checks again).
        const form = document.querySelector('[data-photo-upload]');
        if (!form) return;
        const file = form.querySelector('#gallery-photo');
        const frame = form.querySelector('[data-photo-preview-frame]');
        const preview = form.querySelector('[data-photo-preview]');
        const help = form.querySelector('[data-photo-preview-help]');
        const check = form.querySelector('[data-photo-check]');
        const fx = form.querySelector('[data-photo-focus-x]');
        const fy = form.querySelector('[data-photo-focus-y]');
        file.addEventListener('change', function () {
            const chosen = file.files && file.files[0];
            if (!chosen) return;
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(chosen.type)) { check.textContent = 'That file is not a JPG, PNG or WebP image.'; file.value = ''; return; }
            if (chosen.size > 5 * 1024 * 1024) { check.textContent = 'That photo is larger than 5 MB.'; file.value = ''; return; }
            preview.onload = function () {
                const ok = preview.naturalWidth >= 200 && preview.naturalHeight >= 200 && preview.naturalWidth <= 4500 && preview.naturalHeight <= 4500;
                check.textContent = ok ? chosen.name + ' (' + preview.naturalWidth + ' × ' + preview.naturalHeight + ') is ready to add.'
                    : 'This photo is ' + preview.naturalWidth + ' × ' + preview.naturalHeight + ' pixels; it must be between 200 × 200 and 4500 × 4500.';
            };
            preview.src = URL.createObjectURL(chosen);
            frame.hidden = false;
            help.hidden = false;
        });
        preview.addEventListener('click', function (event) {
            const rect = preview.getBoundingClientRect();
            fx.value = String(Math.round(Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)) * 100));
            fy.value = String(Math.round(Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height)) * 100));
            preview.style.objectPosition = fx.value + '% ' + fy.value + '%';
        });
    });
</script>
