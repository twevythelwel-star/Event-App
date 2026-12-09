            <section aria-labelledby="photos-heading">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; gap: 12px;">
                    <h2 id="photos-heading" class="eb-text-section-title eb-m-0">Photos</h2>
                    <span style="font-size: 11px; color: var(--color-legacy-muted);">From this listing</span>
                </div>

                <ul class="gallery-scroll" style="list-style: none; margin: 0; padding: 0;">
                    @foreach($photos as $photo)
                        <li class="gallery-item">
                            <button type="button" class="gallery-open" data-lightbox-src="{{ $photo['image']->src }}" data-lightbox-caption="{{ $photo['caption'] }}{{ $photo['kind'] === 'illustrative' ? ' (illustrative photo)' : '' }}"
                                aria-label="Open photo {{ $loop->iteration }} of {{ $loop->count }}: {{ $photo['caption'] }}" aria-haspopup="dialog">
                                {{-- A photo that cannot be loaded is left out rather than shown as a broken tile. --}}
                                <x-responsive-image :image="$photo['image']" alt="" sizes="220px" data-csp-error="img.remove-gallery-item" />
                            </button>
                            <div class="gallery-caption">
                                {{ $photo['caption'] }}
                                @if($photo['kind'] === 'illustrative')<span class="gallery-tag">Illustrative photo</span>@endif
                            </div>
                        </li>
                    @endforeach
                </ul>
                {{-- The photo viewer: a native dialog (focus moves in, Escape closes, focus returns to the photo opened),
                     with previous/next buttons and the arrow keys, and the caption read out with each photo. --}}
                <dialog class="eb-lightbox" id="photo-lightbox" aria-labelledby="photo-lightbox-caption">
                    <figure>
                        <img id="photo-lightbox-image" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="" decoding="async">
                        <figcaption>
                            <span id="photo-lightbox-caption" aria-live="polite"></span>
                            <span class="eb-lightbox-nav">
                                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-lightbox-step="-1" aria-label="Previous photo">‹</button>
                                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-lightbox-step="1" aria-label="Next photo">›</button>
                                <button type="button" class="eb-btn eb-btn-primary eb-btn-sm" data-lightbox-close>Close</button>
                            </span>
                        </figcaption>
                    </figure>
                </dialog>
            </section>
