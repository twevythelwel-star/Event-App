    document.addEventListener('DOMContentLoaded', function () {
        // Ticket rows
        const rows = document.getElementById('tier-rows');
        const template = document.getElementById('tier-template');
        const empty = document.getElementById('tier-empty');
        let next = rows.children.length;
        const sync = () => { empty.hidden = rows.children.length > 0; };
        document.getElementById('add-tier').addEventListener('click', function () {
            rows.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(next++)));
            sync();
            rows.lastElementChild.querySelector('input').focus();
        });
        rows.addEventListener('eb:confirmed', function (event) {
            const button = event.target.closest('[data-remove-tier]');
            if (!button) return;
            button.closest('[data-tier-row]').remove();
            sync();
        });

        const menuRows = document.getElementById('studio-menu-rows');
        if (menuRows) {
            const menuTemplate = document.getElementById('studio-menu-template');
            const emptyMenu = document.getElementById('studio-menu-empty');
            let menuIndex = 0;
            document.getElementById('studio-add-menu').addEventListener('click', function () {
                const fragment = menuTemplate.content.cloneNode(true);
                const row = fragment.querySelector('[data-menu-row]');
                row.querySelectorAll('[data-menu-field]').forEach(function (field) {
                    const key = field.dataset.menuField;
                    field.name = 'menu_items[' + menuIndex + '][' + key + ']';
                    field.id = 'studio-menu-' + menuIndex + '-' + key;
                    const label = field.closest('.eb-form-group')?.querySelector('label.eb-label');
                    if (label) {
                        label.htmlFor = field.id;
                    }
                });
                menuIndex++;
                menuRows.appendChild(fragment);
                emptyMenu.hidden = true;
                row.querySelector('[data-menu-field="name"]').focus();
            });
            menuRows.addEventListener('click', function (event) {
                const remove = event.target.closest('[data-menu-remove]');
                if (!remove) return;
                remove.closest('[data-menu-row]').remove();
                emptyMenu.hidden = menuRows.children.length > 0;
            });
        }

        // Ticket designer: each ticket type's mockup follows its fields and the event's name and date.
        const ticketRows = document.getElementById('tier-rows');
        if (ticketRows) {
            const money = (v) => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(parseFloat(v || '0') || 0);
            const fieldValue = (name) => (document.querySelector('[name="' + name + '"]') || {}).value || '';
            const when = function () {
                const date = fieldValue('event_date_iso');
                const start = fieldValue('start_time');
                if (!date) return 'Date to be announced';
                const d = new Date(date + 'T' + (start || '12:00'));
                return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) + (start ? ' · ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }) : '');
            };
            const paint = function (row) {
                const skin = row.querySelector('.eb-ticket-skin');
                if (!skin) return;
                const pick = (suffix) => (row.querySelector('[name$="[' + suffix + ']"]') || {}).value;
                const early = pick('early_bird_price');
                skin.dataset.design = pick('design_style') || 'premium_minimal';
                skin.dataset.accent = pick('accent_color') || 'indigo';
                skin.dataset.bg = pick('background_style') || 'solid';
                skin.querySelector('[data-mock-name]').textContent = pick('name') || 'Ticket name';
                skin.querySelector('[data-mock-price]').textContent = early ? money(early) + ' early bird' : money(pick('price'));
                skin.querySelector('[data-mock-event]').textContent = fieldValue('title') || 'Your event';
                skin.querySelector('[data-mock-when]').textContent = when();
                skin.classList.add('is-updating');
                setTimeout(() => skin.classList.remove('is-updating'), 160);
            };
            ticketRows.querySelectorAll('[data-tier-row]').forEach(paint);
            ticketRows.addEventListener('input', (e) => { const row = e.target.closest('[data-tier-row]'); if (row) paint(row); });
            ticketRows.addEventListener('change', (e) => { const row = e.target.closest('[data-tier-row]'); if (row) paint(row); });
            ticketRows.addEventListener('click', function (e) {
                const toggle = e.target.closest('[data-ticket-mode]');
                if (!toggle) return;
                const designer = toggle.closest('[data-ticket-designer]');
                designer.querySelector('.eb-ticket-skin').dataset.mode = toggle.dataset.ticketMode;
                designer.querySelectorAll('[data-ticket-mode]').forEach(b => b.setAttribute('aria-pressed', b === toggle ? 'true' : 'false'));
            });
            ['title', 'event_date_iso', 'start_time'].forEach(function (name) {
                document.querySelector('[name="' + name + '"]')?.addEventListener('input', () => ticketRows.querySelectorAll('[data-tier-row]').forEach(paint));
            });
            new MutationObserver(() => ticketRows.querySelectorAll('[data-tier-row]').forEach(paint)).observe(ticketRows, { childList: true });
        }

        // Auto-enable Zelle / Cash App / Bank toggles as soon as the host types a handle or instructions
        [['zelle', ['zelle_handle', 'zelle_instructions']], ['cashapp', ['cashapp_handle', 'cash_app_instructions']], ['bank', ['bank_transfer_instructions']]].forEach(function ([toggleKey, fieldNames]) {
            const toggle = document.querySelector('[data-payment-toggle="' + toggleKey + '"]');
            if (!toggle) return;
            fieldNames.forEach(function (fieldName) {
                const inputEl = document.querySelector('[name="' + fieldName + '"]');
                if (!inputEl) return;
                inputEl.addEventListener('input', function () {
                    if (inputEl.value.trim() !== '') { toggle.checked = true; }
                });
            });
        });

        // Pickup windows
        const windowRows = document.querySelector('[data-window-rows]');
        if (windowRows) {
            let windowIndex = windowRows.children.length;
            document.querySelector('[data-window-add]').addEventListener('click', function () {
                windowRows.insertAdjacentHTML('beforeend', document.getElementById('window-template').innerHTML.replaceAll('__I__', String(windowIndex++)));
                windowRows.lastElementChild.querySelector('input').focus();
            });
            windowRows.addEventListener('click', function (event) {
                const remove = event.target.closest('[data-window-remove]');
                if (remove) remove.closest('[data-window-row]').remove();
            });
        }

        // Map lookup: the host chooses one of the places the mapping service returns; only that choice is pinned.
        const lookup = document.querySelector('[data-map-lookup]');
        const countryField = document.querySelector('[name="country_code"]');
        const countryLocationFields = document.querySelectorAll('[data-location-country-fields]');
        const updateCountryFields = () => {
            const country = (countryField?.value || 'US').toUpperCase();
            countryLocationFields.forEach(function (group) {
                const active = group.dataset.locationCountryFields === (country === 'US' ? 'US' : 'OTHER');
                group.hidden = !active;
                group.querySelectorAll('input, select, textarea').forEach(function (field) { field.disabled = !active; });
            });
        };
        if (countryField) {
            countryField.addEventListener('change', updateCountryFields);
            updateCountryFields();
        }
        if (lookup) {
            const status = lookup.querySelector('[data-map-status]');
            const list = lookup.querySelector('[data-map-results]');
            const token = lookup.querySelector('[data-location-token]');
            const chosen = lookup.querySelector('[data-map-chosen]');
            const current = lookup.querySelector('[data-map-current]');
            const value = (name) => (document.querySelector('[name="' + name + '"]:not(:disabled)') || {}).value || '';
            lookup.querySelector('[data-map-find]').addEventListener('click', async function () {
                if (lookup.dataset.enabled !== '1') { status.textContent = 'Map lookup is not set up for this site. Check the address carefully; no map pin will be shown.'; return; }
                const address = [value('street_address'), value('venue_building_name'), value('city'), value('state_code'), value('zip_code')].filter(Boolean).join(', ');
                status.textContent = 'Looking up…';
                list.hidden = true; list.innerHTML = '';
                try {
                    const response = await fetch(lookup.dataset.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('input[name="_token"]').value },
                        body: JSON.stringify({ address: address, country_code: value('country_code') || 'US' }) });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Lookup failed');
                    status.textContent = data.message || 'Choose the place that matches your venue.';
                    (data.results || []).forEach(function (result, index) {
                        const li = document.createElement('li');
                        const label = document.createElement('label'); label.className = 'eb-choice-label';
                        const radio = document.createElement('input'); radio.type = 'radio'; radio.name = 'map_result'; radio.value = String(index);
                        radio.addEventListener('change', function () {
                            token.value = result.token;
                            if (current) current.hidden = true;
                            chosen.hidden = !result.preview;
                            if (result.preview) { chosen.querySelector('img').src = result.preview; chosen.querySelector('figcaption').textContent = result.label; }
                            status.textContent = 'This place will be pinned when you save.';
                        });
                        const text = document.createElement('span'); text.textContent = result.label;
                        label.append(radio, text); li.appendChild(label); list.appendChild(li);
                    });
                    list.hidden = (data.results || []).length === 0;
                } catch (error) {
                    status.textContent = 'The map lookup did not work just now. You can save without a pin and try again later.';
                }
            });
            ['street_address', 'venue_building_name', 'city', 'state_code', 'zip_code', 'country_code'].forEach(function (name) {
                document.querySelectorAll('[name="' + name + '"]').forEach(function (field) {
                    field.addEventListener('change', function () {
                        token.value = '';
                        chosen.hidden = true;
                        if (current) current.hidden = true;
                    });
                });
            });
        }

        // Fill the displayed date from the date picker when it is empty
        const date = document.getElementById('eb-field-event_date_iso');
        const shown = document.getElementById('eb-field-date_str');
        if (date && shown) {
            date.addEventListener('change', function () {
                if (shown.value.trim() !== '' || !date.value) return;
                const d = new Date(date.value + 'T12:00:00');
                shown.value = d.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
            });
        }

        // Flyer preview and size check (the server checks again)
        const input = document.getElementById('flyer-input');
        const preview = document.getElementById('flyer-preview');
        const check = document.getElementById('flyer-check');
        input.addEventListener('change', function () {
            const file = input.files && input.files[0];
        if (!file) return;
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                check.textContent = 'That file is not a JPG, PNG or WebP image.';
                input.value = '';
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                check.textContent = 'That image is larger than 5 MB.';
                input.value = '';
                return;
            }
            check.textContent = file.name + ' (' + (file.size / 1024 / 1024).toFixed(2) + ' MB) will be uploaded when you save.';
            preview.src = URL.createObjectURL(file);
            preview.hidden = false;
            // The pixel-size check, the focal previews and the crop choice need the new image's own dimensions.
            preview.onload = function () {
                const w = preview.naturalWidth, h = preview.naturalHeight;
                if (w < 300 || h < 200 || w > 4500 || h > 4500) {
                    check.textContent = 'This image is ' + w + ' × ' + h + ' pixels; it must be between 300 × 200 and 4500 × 4500.';
                }
                if (focalTools) focalTools.hidden = false;
                focalImages.forEach(img => { img.src = preview.src; });
                if (cropSelect) { cropSelect.disabled = false; applyCrop(); }
            };

            // Update all preview images
            const previewImages = ['preview-flyer-desktop', 'preview-flyer-tablet', 'preview-flyer-mobile'];
            previewImages.forEach(id => {
                const img = document.getElementById(id);
                if (img) img.src = URL.createObjectURL(file);
            });
        });

        // Focal point: the sliders (keyboard) or a click on the flyer set it; the card, banner and square previews
        // show live what each place on the site will keep in view.
        const posX = document.getElementById('flyer-position-x');
        const posY = document.getElementById('flyer-position-y');
        const focalTools = document.querySelector('[data-focal-tools]');
        const focalImages = document.querySelectorAll('[data-focal-preview]');
        const cropSelect = document.getElementById('flyer-crop');
        function applyCrop() {
            const ids = ['flyer-crop-x', 'flyer-crop-y', 'flyer-crop-width', 'flyer-crop-height'].map(id => document.getElementById(id));
            const ratio = parseFloat(cropSelect && cropSelect.value);
            const w = preview.naturalWidth, h = preview.naturalHeight;
            if (!ratio || !w || !h || !input.files.length) { ids.forEach(f => { f.value = ''; }); return; }
            // The largest area of that shape, centred on the focal point and kept inside the image (in percent).
            let cw = 100, ch = 100;
            if (w / h > ratio) { cw = Math.round((h * ratio) / w * 100); } else { ch = Math.round((w / ratio) / h * 100); }
            const cx = Math.max(0, Math.min(100 - cw, Math.round(Number(posX.value) - cw / 2)));
            const cy = Math.max(0, Math.min(100 - ch, Math.round(Number(posY.value) - ch / 2)));
            [cx, cy, cw, ch].forEach((value, i) => { ids[i].value = String(value); });
        }
        if (posX && posY) {
            const updatePositionDisplay = () => {
                const helpText = posX.parentElement.nextElementSibling;
                if (helpText) {
                    helpText.textContent = 'Horizontal: ' + posX.value + '%, Vertical: ' + posY.value + '%';
                }
                focalImages.forEach(img => { img.style.objectPosition = posX.value + '% ' + posY.value + '%'; });
                preview.style.setProperty('--focal-x', posX.value + '%');
                preview.style.setProperty('--focal-y', posY.value + '%');
                applyCrop();
            };
            posX.addEventListener('input', updatePositionDisplay);
            posY.addEventListener('input', updatePositionDisplay);
            preview.addEventListener('click', function (event) {
                // The preview shows the whole image (contain): map the click to the picture inside its letterbox.
                const rect = preview.getBoundingClientRect();
                const scale = Math.min(rect.width / preview.naturalWidth, rect.height / preview.naturalHeight);
                const shownW = preview.naturalWidth * scale, shownH = preview.naturalHeight * scale;
                const left = rect.left + (rect.width - shownW) / 2, top = rect.top + (rect.height - shownH) / 2;
                posX.value = String(Math.round(Math.max(0, Math.min(1, (event.clientX - left) / shownW)) * 100));
                posY.value = String(Math.round(Math.max(0, Math.min(1, (event.clientY - top) / shownH)) * 100));
                updatePositionDisplay();
            });
            if (cropSelect) cropSelect.addEventListener('change', applyCrop);
            updatePositionDisplay();
        }

        // Device preview switching with smooth transitions
        const previewContainer = document.getElementById('event-preview-container');
        const previewDesktop = document.getElementById('event-preview-desktop');
        const previewTablet = document.getElementById('event-preview-tablet');
        const previewMobile = document.getElementById('event-preview-mobile');
        const deviceButtons = document.querySelectorAll('[data-preview-device]');

        if (previewContainer && previewDesktop && previewTablet && previewMobile) {
            deviceButtons.forEach(button => {
                button.addEventListener('click', function () {
                    const device = this.dataset.previewDevice;

                    // Set container width for smooth transition
                    previewContainer.style.transition = 'width 0.3s ease, height 0.3s ease';
                    switch (device) {
                        case 'desktop':
                            previewContainer.style.width = '100%';
                            break;
                        case 'tablet':
                            previewContainer.style.width = '768px';
                            break;
                        case 'mobile':
                            previewContainer.style.width = '375px';
                            break;
                    }

                    // Hide all previews first
                    previewDesktop.style.display = 'none';
                    previewTablet.style.display = 'none';
                    previewMobile.style.display = 'none';

                    // Show selected preview after transition
                    setTimeout(() => {
                        switch (device) {
                            case 'desktop':
                                previewDesktop.style.display = 'block';
                                break;
                            case 'tablet':
                                previewTablet.style.display = 'block';
                                break;
                            case 'mobile':
                                previewMobile.style.display = 'block';
                                break;
                        }
                    }, 100);

                    // Update button states
                    deviceButtons.forEach(btn => btn.classList.remove('eb-btn-primary'));
                    deviceButtons.forEach(btn => btn.classList.add('eb-btn-secondary'));
                    this.classList.remove('eb-btn-secondary');
                    this.classList.add('eb-btn-primary');
                });
            });

            // Set initial state
            if (deviceButtons.length > 0) {
                deviceButtons[0].click();
            }
        }
    });
(function () {
    // Progressive disclosure helpers: section completion chips and the "Show advanced options" toggle.
    // Everything here is an enhancement — the <details> elements work without it.
    const form = document.querySelector('#event-studio-form, form[action*="events"]');

    // "Show advanced options" opens or closes every collapsible section on the page.
    document.querySelectorAll('[data-advanced-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const panels = Array.from(document.querySelectorAll('details.eb-progressive'));
            const open = !panels.every(function (panel) { return panel.open; });
            panels.forEach(function (panel) { panel.open = open; });
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            const label = button.querySelector('[data-advanced-toggle-label]');
            if (label) { label.textContent = open ? 'Hide advanced options' : 'Show advanced options'; }
        });
    });

    if (!form) { return; }

    // Completion chips: one per studio section, kept in sync as the host types.
    const sections = Array.from(form.querySelectorAll('[data-studio-section]'));
    const chipFor = function (section) {
        if (section._ebStatusChip !== undefined) { return section._ebStatusChip; }
        const header = section.querySelector('.eb-card-header, .card-header');
        if (!header) { section._ebStatusChip = null; return null; }
        const chip = document.createElement('span');
        chip.className = 'eb-section-status';
        chip.dataset.ebSectionStatus = section.dataset.studioSection;
        header.appendChild(chip);
        section._ebStatusChip = chip;
        return chip;
    };
    const refreshChips = function () {
        sections.forEach(function (section) {
            const chip = chipFor(section);
            if (!chip) { return; }
            let status = 'optional';
            if (section.id === 'studio-event-compliance') {
                const boxes = Array.from(section.querySelectorAll('[data-compliance-declaration]')).filter(function (b) { return !b.disabled; });
                status = boxes.length > 0 && boxes.every(function (b) { return b.checked; }) ? 'complete' : 'incomplete';
            } else {
                const required = Array.from(section.querySelectorAll('[required]')).filter(function (el) {
                    return !el.disabled && el.type !== 'hidden' && el.offsetParent !== null;
                });
                if (required.length > 0) {
                    status = required.every(function (el) { return String(el.value || '').trim() !== ''; }) ? 'complete' : 'incomplete';
                }
            }
            chip.className = 'eb-section-status is-' + status;
            chip.textContent = { complete: 'Complete', incomplete: 'Needs attention', optional: 'Optional' }[status];
        });
    };
    form.addEventListener('input', refreshChips);
    form.addEventListener('change', refreshChips);
    // Ticket and menu rows are added and removed dynamically.
    new MutationObserver(refreshChips).observe(form, { childList: true, subtree: true });
    refreshChips();

    // Anchor jumps (studio nav, "Go there" links) open a collapsed section before scrolling to it.
    document.addEventListener('click', function (event) {
        const link = event.target.closest('a[href^="#"]');
        if (!link) { return; }
        const target = document.getElementById(link.getAttribute('href').slice(1));
        const details = target && target.closest('details.eb-progressive');
        if (details && !details.open) { details.open = true; }
    });
})();
