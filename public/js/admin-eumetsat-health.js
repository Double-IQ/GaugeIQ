(() => {
    'use strict';

    const card = document.getElementById('eumetsatHealth');
    if (!card) return;

    const params = new URLSearchParams(window.location.search);
    const requestedLocation = Number.parseInt(params.get('location') || '1', 10);
    const locationId = [1, 2].includes(requestedLocation) ? requestedLocation : 1;

    const el = id => document.getElementById(id);
    const overall = el('eumetsatHealthOverall');
    const summary = el('eumetsatHealthSummary');
    const checked = el('eumetsatHealthChecked');
    const cloudState = el('eumetsatCloudState');
    const rainState = el('eumetsatRainState');
    const cloudTime = el('eumetsatCloudTime');
    const rainTime = el('eumetsatRainTime');
    const cloudWorkerState = el('eumetsatCloudWorkerState');
    const cloudWorkerMessage = el('eumetsatCloudWorkerMessage');
    const lightningWorkerState = el('eumetsatLightningWorkerState');
    const lightningWorkerMessage = el('eumetsatLightningWorkerMessage');

    const formatAge = minutes => {
        if (!Number.isFinite(minutes) || minutes < 0) return 'Age unavailable';
        if (minutes < 60) return Math.round(minutes) + ' min ago';
        const hours = Math.floor(minutes / 60);
        const remainder = Math.round(minutes % 60);
        return hours + ' hr' + (hours === 1 ? '' : 's') + (remainder ? ' ' + remainder + ' min' : '') + ' ago';
    };

    const formatObservation = value => {
        const timestamp = Date.parse(String(value || ''));
        if (!Number.isFinite(timestamp)) return 'Latest observation unavailable';
        return 'Latest · ' + new Date(timestamp).toLocaleString('en-ZA', {
            timeZone: 'Africa/Johannesburg', day: '2-digit', month: 'short',
            hour: '2-digit', minute: '2-digit', hour12: false
        }) + ' SAST';
    };

    const renderFeed = (timestampValue, stateElement, timeElement, now) => {
        const timestamp = Date.parse(String(timestampValue || ''));
        if (!Number.isFinite(timestamp)) {
            stateElement.textContent = 'Unavailable';
            stateElement.className = 'eumetsat-health-feed-state is-unavailable';
            timeElement.textContent = 'Latest observation unavailable';
            return 'unavailable';
        }
        const ageMinutes = Math.max(0, (now - timestamp) / 60000);
        const state = ageMinutes < 120 ? 'healthy' : ageMinutes < 240 ? 'delayed' : 'stale';
        const label = ageMinutes < 120 ? 'Operational'
            : ageMinutes < 240 ? 'Delayed'
            : ageMinutes < 360 ? 'Significantly delayed' : 'Stale';
        stateElement.textContent = label;
        stateElement.className = 'eumetsat-health-feed-state is-' + state;
        timeElement.textContent = formatObservation(timestampValue) + ' · ' + formatAge(ageMinutes);
        return state;
    };

    const renderWorker = (worker, stateElement, messageElement) => {
        if (!stateElement || !messageElement) return;
        const status = String(worker?.status || 'idle');
        const states = {
            online: ['Operational', 'healthy'],
            running: ['Refreshing', 'checking'],
            skipped: ['Already running', 'checking'],
            failed: ['Refresh failed', 'unavailable'],
            idle: ['Not run', 'unavailable']
        };
        const [label, className] = states[status] || ['Status unknown', 'unavailable'];
        stateElement.textContent = label;
        stateElement.className = 'eumetsat-health-feed-state is-' + className;
        const details = [];
        const lastSuccess = Date.parse(String(worker?.last_success_at || ''));
        if (Number.isFinite(lastSuccess)) {
            details.push('Last successful refresh · ' + new Date(lastSuccess).toLocaleString('en-ZA', {
                timeZone: 'Africa/Johannesburg', day: '2-digit', month: 'short',
                hour: '2-digit', minute: '2-digit', hour12: false
            }) + ' SAST');
        }
        const coverageEnd = Date.parse(String(worker?.source_coverage_end || ''));
        if (Number.isFinite(coverageEnd)) {
            details.push('Coverage through · ' + new Date(coverageEnd).toLocaleString('en-ZA', {
                timeZone: 'Africa/Johannesburg', day: '2-digit', month: 'short',
                hour: '2-digit', minute: '2-digit', hour12: false
            }) + ' SAST · ' + formatAge(Math.max(0, (Date.now() - coverageEnd) / 60000)));
        }
        details.push(String(worker?.message || 'No worker status has been recorded.'));
        messageElement.textContent = details.join(' · ').slice(0, 320);
    };

    const render = (schedule, workerStatus) => {
        const workers = workerStatus?.observed_feeds || {};
        renderWorker(workers.cloud, cloudWorkerState, cloudWorkerMessage);
        renderWorker(workers.lightning, lightningWorkerState, lightningWorkerMessage);
        const diagnostics = schedule?.diagnostics || {};
        const latest = diagnostics.latestByLayer || {};
        const now = Date.now();
        const cloud = renderFeed(latest['mtg_fci:clm'], cloudState, cloudTime, now);
        const rain = renderFeed(latest['msg_fes:h60b'], rainState, rainTime, now);
        const checkedAt = Date.parse(String(diagnostics.catalogueCheckedAt || ''));
        checked.textContent = Number.isFinite(checkedAt)
            ? 'Catalogue checked · ' + new Date(checkedAt).toLocaleTimeString('en-ZA', {
                timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit', hour12: false
            }) + ' SAST'
            : 'Last checked unavailable';

        const states = [cloud, rain];
        const ageMinutes = [
            Date.parse(String(latest['mtg_fci:clm'] || '')),
            Date.parse(String(latest['msg_fes:h60b'] || ''))
        ].filter(Number.isFinite).map(timestamp => Math.max(0, (now - timestamp) / 60000));
        const worstAge = ageMinutes.length ? Math.max(...ageMinutes) : NaN;
        const state = states.includes('unavailable') ? 'unavailable'
            : worstAge < 120 ? 'healthy'
            : worstAge < 240 ? 'delayed'
            : 'stale';
        const severityLabel = worstAge >= 360 ? 'Feed data stale'
            : worstAge >= 240 ? 'Significantly delayed'
            : state === 'healthy' ? 'Feeds operational'
            : state === 'delayed' ? 'Feed delay detected' : 'Feed status unavailable';
        overall.className = 'eumetsat-health-overall is-' + state;
        overall.textContent = severityLabel;
        summary.textContent = state === 'healthy'
            ? 'Cloud and precipitation observations less than two hours old are considered operational.'
            : state === 'delayed'
                ? 'One or more EUMETSAT feeds are 2 to under 4 hours old. GaugeIQ keeps the last good data for each layer independently.'
                : state === 'stale' && worstAge < 360
                    ? 'One or more EUMETSAT feeds are 4 to under 6 hours old and significantly delayed. GaugeIQ keeps the last good data for each layer independently.'
                    : state === 'stale'
                        ? 'One or more EUMETSAT feeds are at least 6 hours old. GaugeIQ keeps the last good data for each layer independently.'
                        : 'GaugeIQ could not confirm the current feed status. Previously prepared map frames are left unchanged.';
    };

    const fail = () => {
        overall.className = 'eumetsat-health-overall is-unavailable';
        overall.textContent = 'Status check failed';
        summary.textContent = 'GaugeIQ could not reach the EUMETSAT observation catalogue. Existing complete map frames remain unchanged.';
        cloudState.textContent = 'Unavailable';
        cloudState.className = 'eumetsat-health-feed-state is-unavailable';
        cloudTime.textContent = 'Latest observation unavailable';
        rainState.textContent = 'Unavailable';
        rainState.className = 'eumetsat-health-feed-state is-unavailable';
        rainTime.textContent = 'Latest observation unavailable';
        checked.textContent = 'Catalogue check failed';
        renderWorker({status: 'failed', message: 'Admin worker status request failed.'}, cloudWorkerState, cloudWorkerMessage);
        renderWorker({status: 'failed', message: 'Admin worker status request failed.'}, lightningWorkerState, lightningWorkerMessage);
    };

    const refresh = async () => {
        try {
            const [response, workerResponse] = await Promise.all([
                fetch('api/weather-map-frames.php?location_id=' + locationId, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                }),
                fetch('api/admin-eumetsat-prefetch.php', {
                    cache: 'no-store',
                    credentials: 'same-origin'
                })
            ]);
            if (!response.ok) throw new Error('Catalogue request failed (' + response.status + ').');
            const schedule = await response.json();
            const workerStatus = workerResponse.ok ? await workerResponse.json() : {};
            render(schedule, workerStatus);
        } catch (error) {
            console.warn('GaugeIQ EUMETSAT service health check failed:', error);
            fail();
        }
    };

    refresh();
    window.setInterval(refresh, 5 * 60 * 1000);
})();
