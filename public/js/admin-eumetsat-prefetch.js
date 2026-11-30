(() => {
    const button = document.getElementById('runEumetsatPrefetch');
    const status = document.getElementById('eumetsatPrefetchStatus');
    const diagnosticsView = document.getElementById('eumetsatPrefetchDiagnostics');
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
            const bounds = item.regionBounds || {};
            const coverage = item.tileCoverage || {};
            const boundsText = ['west', 'south', 'east', 'north'].every(key => Number.isFinite(Number(bounds[key])))
                ? 'W ' + Number(bounds.west).toFixed(4) + '°, S ' + Number(bounds.south).toFixed(4) +
                    '°, E ' + Number(bounds.east).toFixed(4) + '°, N ' + Number(bounds.north).toFixed(4) + '°'
                : 'Not recorded yet';
            const zoomRows = Array.isArray(coverage.zoomLevels) ? coverage.zoomLevels.map(level =>
                'z' + Number(level.zoom) + ': ' + Number(level.tileCount) + ' tiles'
            ).join(' · ') : 'Not recorded yet';
            const maxTiles = Number.isFinite(Number(coverage.maximumTilesForFourFrames))
                ? Number(coverage.maximumTilesForFourFrames).toLocaleString() : 'Unknown';
            return '<section class="admin-prefetch-diagnostic-location"><strong>Location ' + id + '</strong>' +
                '<dl><dt>Cloud feed latest</dt><dd>' + fmt(layers['msg_fes:clm']) + '</dd>' +
                '<dt>Precipitation feed latest</dt><dd>' + fmt(layers['msg_fes:h60b']) + '</dd>' +
                '<dt>Latest shared observation</dt><dd>' + fmt(item.latestCommon) + ' · ' + age + ' old</dd>' +
                '<dt>Saved download bounds</dt><dd>' + boundsText + '</dd>' +
                '<dt>Tiles per zoom (per layer/frame)</dt><dd>' + zoomRows + '</dd>' +
                '<dt>Maximum tiles for four frames</dt><dd>' + maxTiles + '</dd>' +
                '<dt>Prepared frames verified</dt><dd>' + (Number.isFinite(Number(item.preparedFrameCount)) ? Number(item.preparedFrameCount) + ' / 4' : 'Not verified yet') + '</dd></dl>' +
                (frames.length ? '<p>Frames selected: ' + frames.map(fmt).join(' · ') + '</p>' : '') +
                (Array.isArray(item.verifiedPreparedFrames) && item.verifiedPreparedFrames.length ? '<p>Verified ready: ' + item.verifiedPreparedFrames.map(fmt).join(' · ') + '</p>' : '') + '</section>';
        });
        diagnosticsView.replaceChildren();
        if (blocks.length) {
            blocks.forEach(html => { const wrap = document.createElement('div'); wrap.innerHTML = html; diagnosticsView.appendChild(wrap.firstElementChild); });
        }
        const audit = data.live_audit && typeof data.live_audit === 'object' ? data.live_audit : {};
        Object.entries(audit).forEach(([id, result]) => {
            const section = document.createElement('section');
            section.className = 'admin-prefetch-diagnostic-location';
            const heading = document.createElement('strong');
            heading.textContent = 'Live cache audit · Location ' + id + ' · ' +
                (Number(result.ready_count) || 0) + ' / ' + (Number(result.frame_count) || 0) + ' frames ready';
            section.appendChild(heading);
            (Array.isArray(result.frames) ? result.frames : []).forEach(frame => {
                const line = document.createElement('p');
                line.textContent = formatTime(frame.time) + ' · ' +
                    (frame.ready ? 'READY' : 'NOT READY') + ' · marker ' +
                    (frame.marker_valid ? 'valid' : 'missing/invalid') + ' · ' +
                    (Number(frame.tiles_checked) || 0) + ' tiles checked · ' +
                    (Number(frame.missing_tiles) || 0) + ' missing';
                if (Array.isArray(frame.first_missing_tiles) && frame.first_missing_tiles.length) {
                    line.textContent += ' · Missing: ' + frame.first_missing_tiles.join(', ');
                }
                section.appendChild(line);
            });
            diagnosticsView.appendChild(section);
        });
        if (data.live_audit_error) {
            const error = document.createElement('p');
            error.textContent = 'Live cache audit failed: ' + data.live_audit_error;
            diagnosticsView.appendChild(error);
        }
        diagnosticsView.hidden = diagnosticsView.childElementCount === 0;
    };

    let poll = async () => {
        try {
            const response = await fetch(endpoint, { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not read prefetch status.');

            renderDiagnostics(data);
            const progress = data.progress && typeof data.progress === 'object' ? data.progress : null;
            if (progress && progressBar && progressText && progressWrap) {
                const percent = Math.max(0, Math.min(100, Number(progress.percent) || 0));
                progressBar.value = percent;
                progressWrap.hidden = false;
                const where = [progress.layer, progress.zoom !== null && progress.zoom !== undefined ? 'z' + progress.zoom : '', progress.tile ? 'tile ' + progress.tile : ''].filter(Boolean).join(' · ');
                progressText.textContent = 'Location ' + (progress.location || '?') + ' · ' + (Number(progress.completed_tiles) || 0).toLocaleString() + ' / ' + (Number(progress.total_tiles) || 0).toLocaleString() + ' tiles (' + percent + '%)' + (progress.frame ? ' · ' + formatTime(progress.frame) : '') + (where ? ' · ' + where : '') + (progress.stage ? ' · ' + progress.stage : '');
            } else if (progressWrap && data.status !== 'running') {
                progressWrap.hidden = true;
            }
            if (nextExpected) {
                const lastRun = data.finished_at ? new Date(data.finished_at) : null;
                const nextRun = lastRun && !Number.isNaN(lastRun.getTime()) ? new Date(lastRun.getTime() + 3600000) : null;
                nextExpected.textContent = 'Next expected update: ' + (nextRun ? nextRun.toLocaleString() : 'Waiting for first completed prefetch') + ' (hourly schedule)';
            }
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
        if (!window.confirm('Flush ALL downloaded satellite frames for every configured location? This deletes all cached precipitation and cloud tiles and prepared markers. The next prefetch must download all four frames again.')) return;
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
        if (!window.confirm('Run the EUMETSAT satellite prefetch now? This downloads and prepares the latest four observed frames for the configured locations.')) return;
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