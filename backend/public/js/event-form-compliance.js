(function () {
    // Arrangement locations open with their checkbox; the requirements list follows the form as it changes.
    const panel = document.querySelector('[data-requirements-preview]');
    if (!panel) { return; }
    const form = panel.closest('form') || document;
    document.querySelectorAll('[data-arrangement-toggle]').forEach((box) => {
        const target = document.querySelector('[data-arrangement-location="' + box.dataset.arrangementToggle + '"]');
        if (target) { box.addEventListener('change', () => { target.hidden = !box.checked; }); }
    });
    const keys = ['category', 'state_code', 'city', 'compliance_jurisdiction_county', 'compliance_jurisdiction_municipality', 'supports_food_ordering', 'serves_alcohol',
        'food_service_mode', 'alcohol_service_mode', 'uses_licensed_caterer', 'uses_licensed_alcohol_vendor', 'food_prepared_elsewhere', 'food_prep_state_code',
        'food_prep_county', 'food_prep_city', 'alcohol_served_elsewhere', 'alcohol_service_state_code', 'alcohol_service_county', 'alcohol_service_city'];
    const value = (name) => {
        const fields = Array.from(form.querySelectorAll('[name="' + name + '"]')).filter((el) => !el.disabled);
        const box = fields.find((el) => el.type === 'checkbox');
        if (box) { return box.checked ? '1' : '0'; }
        return (fields.find((el) => el.type !== 'hidden') || fields[0])?.value || '';
    };
    let timer = null;
    let last = '';
    function refresh() {
        const body = new FormData();
        keys.forEach((key) => body.append(key, value(key)));
        if (panel.dataset.eventId) { body.append('event_id', panel.dataset.eventId); }
        const signature = new URLSearchParams(body).toString();
        if (signature === last || !value('state_code')) { return; }
        last = signature;
        body.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
        fetch(panel.dataset.previewUrl, { method: 'POST', body, headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then((response) => response.ok ? response.text() : Promise.reject(response.status))
            .then((html) => { panel.innerHTML = html; })
            .catch(() => {});
    }
    const schedule = () => { clearTimeout(timer); timer = setTimeout(refresh, 450); };
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    if (!panel.dataset.eventId) { schedule(); }
})();
(function () {
    // The declarations open once the jurisdiction is given; the server checks the same rule.
    const section = document.querySelector('[data-event-compliance]');
    if (!section) { return; }
    const form = section.closest('form') || document;
    const boxes = section.querySelectorAll('[data-compliance-declaration]');
    const locked = section.querySelector('[data-compliance-locked]');
    const stateLabel = section.querySelector('[data-compliance-state]');
    const field = (name) => Array.from(form.querySelectorAll('[name="' + name + '"]')).find((el) => !el.disabled);
    function refresh() {
        const state = field('state_code');
        const stateText = state ? (state.tagName === 'SELECT' && state.value ? state.options[state.selectedIndex].text : state.value.trim()) : '';
        stateLabel.textContent = stateText || 'choose it under When and where';
        const local = ['compliance_jurisdiction_county', 'compliance_jurisdiction_municipality'].some((name) => (field(name)?.value || '').trim() !== '');
        const ready = stateText !== '' && local;
        boxes.forEach((box) => { box.disabled = !ready; });
        locked.hidden = ready;
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    refresh();
})();
