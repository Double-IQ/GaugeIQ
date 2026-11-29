(() => {
    const button = document.getElementById('runEumetsatPrefetch');
    const status = document.getElementById('eumetsatPrefetchStatus');
    const diagnosticsView = document.getElementById('eumetsatPrefetchDiagnostics');
    if (!button || !status) return;

    const endpoint = 'api/admin-eumetsat-prefetch.php';
    let pollTimer = null;

    const showStatus = (message, state = '') => {
        status.textContent = message;
        status.classList.toggle('is-success', state === 'success');
        status.classList.toggle('is-error', state === 'error');
    };

    const formatTime = value => {
        if (!value) return '';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
    };

    const renderDiagnostics = data => {
        if (!diagnosticsView) return;
        const locations = data.diagnostics && typeof data.diagnostics === 'object' ? data.diagnostics : {};
        const blocks = Object.entries(locations).map(([id, item]) => {
            const layers = item.latestByLayer || {};
            const frames = Array.isArray(item.selectedFrames) ? item.selectedFrames : [];
            const fmt = value => value ? formatTime(value) : 'Unavailable';
            const age = Number.isFinite(Number(item.latestCommonAgeMinutes)) ? Number(item.latestCommonAgeMinutes) + ' min' : 'Unknown';
            return '<section class="admin-prefetch-diagnostic-location"><strong>Location ' + id + '</strong>' +
                '<dl><dt>Cloud feed latest</dt><dd>' + fmt(layers['msg_fes:clm']) + '</dd>' +
                '<dt>Precipitation feed latest</dt><dd>' + fmt(layers['msg_fes:h60b']) + '</dd>' +
                '<dt>Latest shared observation</dt><dd>' + fmt(item.latestCommon) + ' · ' + age + ' old</dd></dl>' +
                (frames.length ? '<p>Frames selected: ' + frames.map(fmt).join(' · ') + '</p>' : '') + '</section>';
        });
        diagnosticsView.replaceChildren();
        if (blocks.length) {
            blocks.forEach(html => { const wrap = document.createElement('div'); wrap.innerHTML = html; diagnosticsView.appendChild(wrap.firstElementChild); });
            diagnosticsView.hidden = false;
        } else diagnosticsView.hidden = true;
    };

    let poll = async () => {
        try {
            const response = await fetch(endpoint, { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not read prefetch status.');

            renderDiagnostics(data);
            if (data.status === 'running') {
                const started = formatTime(data.started_at);
                showStatus('Preparing satellite frames…' + (started ? ' Started ' + started + '.' : ''));
                button.disabled = true;
                schedulePoll();
                return;
            }
            button.disabled = false;
            if (data.status === 'complete') {
                const finished = formatTime(data.finished_at);
                showStatus((data.run_type === 'scheduled' ? 'Last scheduled prefetch completed' : 'Last prefetch completed') + (finished ? ' · ' + finished : '') + '.', 'success');
            } else if (data.status === 'failed') {
                const finished = formatTime(data.finished_at);
                showStatus('Last run failed' + (finished ? ' · ' + finished : '') + (data.message ? ': ' + data.message : '.'), 'error');
            } else {
                showStatus('Waiting for the first scheduled satellite prefetch.');
            }
        } catch (error) {
            button.disabled = false;
            showStatus(error.message || 'Unable to check satellite prefetch status.', 'error');
        }
    };

    const schedulePoll = () => {
        if (pollTimer) window.clearTimeout(pollTimer);
        pollTimer = window.setTimeout(poll, 4000);
    };

    button.addEventListener('click', async () => {
        if (!window.confirm('Run the EUMETSAT satellite prefetch now? This downloads and prepares the latest four observed frames for the configured locations.')) return;
        button.disabled = true;
        button.classList.add('gaugeiq-is-loading');
        showStatus('Starting satellite frame preparation…');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-GaugeIQ-CSRF': button.dataset.csrf || '' }
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not start the satellite prefetch.');
            showStatus('Satellite prefetch started. This may take a few minutes.');
            schedulePoll();
        } catch (error) {
            button.disabled = false;
            showStatus(error.message || 'Unable to start satellite prefetch.', 'error');
            button.classList.remove('gaugeiq-is-loading');
        }
    });

    const originalPoll = poll;
    poll = async () => {
        await originalPoll();
        if (!button.disabled) button.classList.remove('gaugeiq-is-loading');
    };
    poll();
})();