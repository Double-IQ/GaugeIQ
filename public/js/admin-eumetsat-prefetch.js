(() => {
    const button = document.getElementById('runEumetsatPrefetch');
    const status = document.getElementById('eumetsatPrefetchStatus');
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

    const poll = async () => {
        try {
            const response = await fetch(endpoint, { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not read prefetch status.');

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
                showStatus('Last run completed successfully' + (finished ? ' · ' + finished : '') + '.', 'success');
            } else if (data.status === 'failed') {
                const finished = formatTime(data.finished_at);
                showStatus('Last run failed' + (finished ? ' · ' + finished : '') + (data.message ? ': ' + data.message : '.'), 'error');
            } else {
                showStatus('No manual prefetch has been run yet.');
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