    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Main Event Flyer</legend>
        <p class="eb-help-text">JPG, PNG or WebP, up to 5 MB, between 300 × 200 and 4500 × 4500 pixels.</p>
        <div class="eb-grid-2" style="align-items: start;">
            <div class="eb-form-group">
                <label for="flyer-input" class="eb-file-upload">
                    <x-icon name="plus" size="md" />
                    <span class="eb-text-label">{{ $e?->flyer_path ? 'Choose a new flyer to replace the current one' : 'Choose a flyer image' }}</span>
                    <input type="file" id="flyer-input" name="flyer" accept="image/jpeg,image/png,image/webp" class="eb-input" style="max-width: 280px;">
                </label>
                @error('flyer')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
                <p id="flyer-check" class="eb-help-text" role="status" aria-live="polite"></p>
            </div>
            @php $emptyPixel = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; @endphp
            <div>
                <img id="flyer-preview" alt="Flyer preview" src="{{ $e?->flyer_path ? $e->display_image_url : $emptyPixel }}"
                     style="width: 100%; max-height: 260px; object-fit: contain; border-radius: var(--radius-md); border: 1px solid var(--color-border); background: var(--color-background-secondary);" @unless($e?->flyer_path) hidden @endunless>
            </div>
        </div>
        <div class="eb-grid-2">
            <x-form-field name="flyer_alt_text" label="Alt text (accessibility)" :value="$e?->flyer_alt_text" placeholder="Describe the flyer for screen readers" />
            <div class="eb-form-group" role="group" aria-labelledby="flyer-position-group-label">
                <span id="flyer-position-group-label" class="eb-label">Position adjustment (for display)</span>
                <div class="eb-grid-2">
                    <input type="range" name="flyer_position_x" id="flyer-position-x" aria-label="Flyer focus, left to right (percent)" min="0" max="100" value="{{ $e?->flyer_position_x ?? 50 }}" style="width: 100%;">
                    <input type="range" name="flyer_position_y" id="flyer-position-y" aria-label="Flyer focus, top to bottom (percent)" min="0" max="100" value="{{ $e?->flyer_position_y ?? 50 }}" style="width: 100%;">
                </div>
                <p class="eb-help-text">Horizontal: {{ $e?->flyer_position_x ?? 50 }}%, Vertical: {{ $e?->flyer_position_y ?? 50 }}%</p>
            </div>
        </div>
        {{-- Focal point and crop: what each place on the site will show. The original upload is always kept whole. --}}
        <div class="eb-focal-tools" data-focal-tools @unless($e?->flyer_path) hidden @endunless>
            <p class="eb-help-text eb-m-0">Click the flyer above to choose its focal point (or use the sliders). Every place the flyer is cropped keeps that point in view:</p>
            <div class="eb-focal-previews">
                <figure><div class="eb-focal-frame" style="aspect-ratio: 4 / 3;"><img data-focal-preview alt="" src="{{ $e?->flyer_path ? $e->display_image_url : $emptyPixel }}"></div><figcaption>Event card</figcaption></figure>
                <figure><div class="eb-focal-frame" style="aspect-ratio: 16 / 9;"><img data-focal-preview alt="" src="{{ $e?->flyer_path ? $e->display_image_url : $emptyPixel }}"></div><figcaption>Event page banner</figcaption></figure>
                <figure><div class="eb-focal-frame" style="aspect-ratio: 1 / 1;"><img data-focal-preview alt="" src="{{ $e?->flyer_path ? $e->display_image_url : $emptyPixel }}"></div><figcaption>Ticket and lists</figcaption></figure>
            </div>
            <div class="eb-form-group" style="max-width: 360px;">
                <label for="flyer-crop" class="eb-label">Crop a new upload (optional)</label>
                <select id="flyer-crop" class="eb-select eb-input" disabled>
                    <option value="">Keep the whole image</option>
                    <option value="1.7778">Banner, 16:9</option>
                    <option value="1.3333">Card, 4:3</option>
                    <option value="1">Square, 1:1</option>
                </select>
                <input type="hidden" name="flyer_crop_x" id="flyer-crop-x"><input type="hidden" name="flyer_crop_y" id="flyer-crop-y">
                <input type="hidden" name="flyer_crop_width" id="flyer-crop-width"><input type="hidden" name="flyer_crop_height" id="flyer-crop-height">
                <p class="eb-help-text">Choose a new flyer first. The crop is centred on the focal point and shapes only the sizes shown on the site; your original file is kept unchanged.</p>
            </div>
        </div>
    </fieldset>
