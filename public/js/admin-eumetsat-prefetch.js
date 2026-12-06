(() => {
    const button = document.getElementById('runEumetsatPrefetch');
    const status = document.getElementById('eumetsatPrefetchStatus');
    const flushButton = document.getElementById('flushEumetsatFrames');
    const nextExpected = document.getElementById('eumetsatNextExpected');
    const progressWrap = document.getElementById('eumetsatPrefetchProgress');
    const progressBar = document.getElementById('eumetsatPrefetchProgressBar');
    const progressText = document.getElementById('eumetsatPrefetchProgressText');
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
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('en-ZA', {
            timeZone: 'Africa/Johannesburg',
            hourCycle: 'h23'
        }) + ' SAST';
    };


    let poll = async () => {
        try {
            const response = await fetch(endpoint, { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not read prefetch status.');

            const progress = data.progress && typeof data.progress === 'object' ? data.progress : null;
            if (progress && progressBar && progressText && progressWrap) {
                const percent = Math.max(0, Math.min(100, Number(progress.percent) || 0));
                const completed = Math.max(0, Number(progress.completed_tiles) || 0);
                const total = Math.max(0, Number(progress.total_tiles) || 0);
                progressBar.value = percent;
                progressWrap.hidden = false;
                const make = (tag, className, value) => {
                    const element = document.createElement(tag);
                    if (className) element.className = className;
                    if (value !== undefined) element.textContent = value;
                    return element;
                };
                const heading = make('div', 'admin-prefetch-progress-heading');
                heading.append(
                    make('strong', '', 'LOCATION ' + (progress.location || '?')),
                    make('span', 'admin-prefetch-progress-state' + (percent >= 100 ? ' is-complete' : ''), percent >= 100 ? 'COMPLETE' : 'PREPARING')
                );
                const totalLine = make('div', 'admin-prefetch-progress-total');
                totalLine.append(
                    make('strong', '', completed.toLocaleString() + ' / ' + total.toLocaleString()),
                    make('span', '', 'SATELLITE TILES VERIFIED')
                );
                const details = make('div', 'admin-prefetch-progress-metrics');
                const frameStage = String(progress.stage || '');
                const frameMatch = frameStage.match(/verified\s+(\d+)\s+of\s+(\d+)\s+observed\s+frames(?:\s+\(([^)]+)\))?/i);
                const frameValue = frameMatch ? frameMatch[1] + ' / ' + frameMatch[2] : 'Preparing';
                const cadence = frameMatch && frameMatch[3] ? frameMatch[3] : 'Observed frames';
                const tileDetail = [progress.layer ? String(progress.layer).replaceAll('_', ' ') : '', progress.zoom !== null && progress.zoom !== undefined ? 'Zoom ' + progress.zoom : '', progress.tile ? 'Tile ' + progress.tile : ''].filter(Boolean).join(' · ') || 'Tile preparation';
                const metric = (label, value, extra) => {
                    const item = make('div', 'admin-prefetch-progress-metric');
                    item.append(make('span', '', label), make('strong', '', value));
                    if (extra) item.append(make('small', '', extra));
                    details.appendChild(item);
                };
                metric('LATEST OBSERVATION', progress.frame ? formatTime(progress.frame) : 'Waiting for observation');
                metric('FRAME SET', frameValue, cadence);
                if (percent >= 100) metric('PREPARATION', 'All tiles verified');
                else metric('CURRENT TILE', tileDetail);
                progressText.replaceChildren(heading, totalLine, progressBar, details);
            } else if (progressWrap && data.status !== 'running') {
                progressWrap.hidden = true;
            }
            if (nextExpected) {
                const lastRun = data.finished_at ? new Date(data.finished_at) : null;
                const nextRun = lastRun && !Number.isNaN(lastRun.getTime()) ? new Date(lastRun.getTime() + 3600000) : null;
                const make = (tag, className, value) => {
                    const element = document.createElement(tag);
                    if (className) element.className = className;
                    if (value !== undefined) element.textContent = value;
                    return element;
                };
                nextExpected.replaceChildren(
                    make('span', 'admin-prefetch-next-label', 'NEXT EXPECTED UPDATE'),
                    make('strong', '', nextRun ? nextRun.toLocaleTimeString('en-ZA', { timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }) + ' SAST' : 'Waiting for first completed prefetch'),
                    make('small', '', nextRun ? nextRun.toLocaleDateString('en-ZA', { timeZone: 'Africa/Johannesburg', day: '2-digit', month: 'short', year: 'numeric' }) + ' · Hourly cron schedule' : 'Hourly cron schedule')
                );
            }
            if (data.status === 'running') {
                const started = formatTime(data.started_at);
                showStatus('Preparing synchronised observed satellite frames…' + (started ? ' Started ' + started + '.' : ''));
                button.disabled = true;
                schedulePoll();
                return;
            }
            button.disabled = false;
            if (data.status === 'complete') {
                const finished = formatTime(data.finished_at);
                showStatus((data.run_type === 'scheduled' ? 'Last scheduled prefetch completed' : 'Last prefetch completed') + (finished ? ' · ' + finished : '') + '.', 'success');
            } else if (data.status === 'flushed') {
                showStatus(data.message || 'Latest frame invalidated. Run prefetch to rebuild it.', 'success');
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

    if (flushButton) flushButton.addEventListener('click', async () => {
        if (!window.confirm('Flush ALL cached satellite data for every configured location? This deletes the selected observed frames and their prepared markers. The next prefetch rebuilds the complete available frame set.')) return;
        flushButton.disabled = true;
        try {
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: { 'X-GaugeIQ-CSRF': flushButton.dataset.csrf || '', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'action=flush_all'
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not flush all satellite frames.');
            await poll();
        } catch (error) {
            showStatus(error.message || 'Unable to flush all satellite frames.', 'error');
        } finally {
            flushButton.disabled = false;
        }
    });

    button.addEventListener('click', async () => {
        if (!window.confirm('Run the EUMETSAT satellite prefetch now? It selects seven synchronised 30-minute observations when available, otherwise four synchronised hourly observations.')) return;
        button.disabled = true;
        button.classList.add('gaugeiq-is-loading');
        showStatus('Starting satellite frame preparation…');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-GaugeIQ-CSRF': button.dataset.csrf || '', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'action=run'
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not start the satellite prefetch.');
            showStatus('Synchronised observed satellite frames are being prepared. This may take a few minutes.');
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