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
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('en-ZA', {
            timeZone: 'Africa/Johannesburg',
            hourCycle: 'h23'
        }) + ' SAST';
    };

    const renderDiagnostics = data => {
        if (!diagnosticsView) return;
        const locations = data.diagnostics && typeof data.diagnostics === 'object' ? data.diagnostics : {};
        diagnosticsView.replaceChildren();
        const latestObservation = document.getElementById('eumetsatLatestObservation');
        const make = (tag, className, value) => {
            const element = document.createElement(tag);
            if (className) element.className = className;
            if (value !== undefined) element.textContent = value;
            return element;
        };
        const sharedObservations = Object.entries(locations)
            .filter(([, item]) => item && item.latestCommon)
            .map(([id, item]) => {
                const age = Number.isFinite(Number(item.latestCommonAgeMinutes)) ? ' · ' + Number(item.latestCommonAgeMinutes) + ' min old' : '';
                return 'Location ' + id + ': ' + formatTime(item.latestCommon) + age;
            });
        if (latestObservation) latestObservation.textContent = sharedObservations.length
            ? 'LATEST OBSERVATION · ' + sharedObservations.join('  |  ')
            : 'LATEST OBSERVATION · Waiting for a shared cloud and precipitation observation';
        Object.entries(locations).forEach(([id, item]) => {
            const layers = item.latestByLayer || {};
            const frames = Array.isArray(item.selectedFrames) ? item.selectedFrames : [];
            const readyFrames = Array.isArray(item.verifiedPreparedFrames) ? item.verifiedPreparedFrames : [];
            const readySet = new Set(readyFrames.map(value => {
                const time = Date.parse(value);
                return Number.isNaN(time) ? String(value) : String(time);
            }));
            const isReady = value => {
                const time = Date.parse(value);
                return readySet.has(Number.isNaN(time) ? String(value) : String(time));
            };
            const fmt = value => value ? formatTime(value) : 'Unavailable';
            const age = Number.isFinite(Number(item.latestCommonAgeMinutes)) ? Number(item.latestCommonAgeMinutes) + ' min' : 'Unknown';
            const coverage = item.tileCoverage && typeof item.tileCoverage === 'object' ? item.tileCoverage : {};
            const maxTiles = Number.isFinite(Number(coverage.maximumTilesForSelectedObservedFrames))
                ? Number(coverage.maximumTilesForSelectedObservedFrames).toLocaleString() : 'Unknown';
            const expectedFrames = Number.isFinite(Number(item.expectedFrameCount))
                ? Number(item.expectedFrameCount) : frames.length;
            const preparedCount = Number.isFinite(Number(item.preparedFrameCount)) ? Number(item.preparedFrameCount) : readyFrames.length;
            const interpolatedFrames = Number.isFinite(Number(coverage.interpolatedFrames))
                ? Number(coverage.interpolatedFrames) : 0;
            const section = make('section', 'admin-prefetch-diagnostic-location');
            section.appendChild(make('strong', '', 'Location ' + id));
            const dl = make('dl', 'admin-prefetch-diagnostic-facts');
            const fact = (label, value) => {
                dl.append(make('dt', '', label), make('dd', '', value));
            };
            fact('Cloud feed latest', fmt(layers['msg_fes:clm']));
            fact('Precipitation feed latest', fmt(layers['msg_fes:h60b']));
            fact('Latest shared observation', fmt(item.latestCommon) + ' · ' + age + ' old');
            fact('Maximum tiles for selected frames', maxTiles);
            fact('Observed frames verified', preparedCount + ' / ' + expectedFrames);
            fact('Interpolated frames', String(interpolatedFrames));
            section.appendChild(dl);
            if (frames.length) {
                const allReady = frames.length === readyFrames.length && frames.every(isReady);
                const frameHeader = make('div', 'admin-prefetch-frame-header');
                frameHeader.append(
                    make('strong', '', 'OBSERVATION FRAME SET'),
                    make('span', 'admin-prefetch-frame-summary' + (allReady ? ' is-ready' : ''), preparedCount + ' / ' + expectedFrames + ' READY')
                );
                section.appendChild(frameHeader);
                const list = make('ol', 'admin-prefetch-frame-list');
                frames.forEach((frame, index) => {
                    const row = make('li', 'admin-prefetch-frame-row');
                    const time = make('span', 'admin-prefetch-frame-time', fmt(frame));
                    const ready = isReady(frame);
                    row.append(time, make('span', 'admin-prefetch-frame-state' + (ready ? ' is-ready' : ' is-pending'), ready ? 'READY' : 'PENDING'));
                    list.appendChild(row);
                });
                section.appendChild(list);
            }
            diagnosticsView.appendChild(section);
        });
        if (data.api_diagnostic && typeof data.api_diagnostic === 'object') {
            const diagnostic = data.api_diagnostic;
            const section = make('section', 'admin-prefetch-diagnostic-location');
            section.appendChild(make('strong', '', 'Public frames API · Location ' + (diagnostic.locationId || '1')));
            section.appendChild(make('p', '', (diagnostic.checkedAt ? formatTime(diagnostic.checkedAt) + ' · ' : '') + (diagnostic.message || 'No failure detail recorded.')));
            diagnosticsView.appendChild(section);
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