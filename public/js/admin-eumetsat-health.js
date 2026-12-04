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
    const sharedAge = el('eumetsatSharedAge');
    const cloudState = el('eumetsatCloudState');
    const rainState = el('eumetsatRainState');
    const cloudTime = el('eumetsatCloudTime');
    const rainTime = el('eumetsatRainTime');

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
        const state = ageMinutes <= 45 ? 'healthy' : ageMinutes <= 90 ? 'delayed' : 'stale';
        stateElement.textContent = state === 'healthy' ? 'Operational' : state === 'delayed' ? 'Delayed' : 'Stale';
        stateElement.className = 'eumetsat-health-feed-state is-' + state;
        timeElement.textContent = formatObservation(timestampValue) + ' · ' + formatAge(ageMinutes);
        return state;
    };

    const render = schedule => {
        const diagnostics = schedule?.diagnostics || {};
        const latest = diagnostics.latestByLayer || {};
        const now = Date.now();
        const cloud = renderFeed(latest['msg_fes:clm'], cloudState, cloudTime, now);
        const rain = renderFeed(latest['msg_fes:h60b'], rainState, rainTime, now);
        const commonAge = Number(diagnostics.latestCommonAgeMinutes);
        sharedAge.textContent = Number.isFinite(commonAge) ? formatAge(commonAge) : 'Unavailable';

        const checkedAt = Date.parse(String(schedule?.refreshedAt || ''));
        checked.textContent = Number.isFinite(checkedAt)
            ? 'Catalogue checked · ' + new Date(checkedAt).toLocaleTimeString('en-ZA', {
                timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit', hour12: false
            }) + ' SAST'
            : 'Last checked unavailable';

        const states = [cloud, rain];
        const state = states.includes('unavailable') ? 'unavailable'
            : states.includes('stale') ? 'stale'
            : states.includes('delayed') ? 'delayed' : 'healthy';
        overall.className = 'eumetsat-health-overall is-' + state;
        overall.textContent = state === 'healthy' ? 'Feeds operational'
            : state === 'delayed' ? 'Feed delay detected'
            : state === 'stale' ? 'Feed data stale' : 'Feed status unavailable';
        summary.textContent = state === 'healthy'
            ? 'Cloud and precipitation observations are arriving within the expected monitoring window.'
            : state === 'delayed'
                ? 'One or more EUMETSAT feeds are running behind. GaugeIQ keeps displaying the last complete, timestamp-matched frames.'
                : state === 'stale'
                    ? 'One or more EUMETSAT feeds have not published a recent observation. GaugeIQ keeps the last complete frames rather than mixing timestamps.'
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
        sharedAge.textContent = 'Unavailable';
        checked.textContent = 'Catalogue check failed';
    };

    const refresh = async () => {
        try {
            const response = await fetch('api/weather-map-frames.php?location_id=' + locationId, {
                cache: 'no-store',
                credentials: 'same-origin'
            });
            if (!response.ok) throw new Error('Catalogue request failed (' + response.status + ').');
            render(await response.json());
        } catch (error) {
            console.warn('GaugeIQ EUMETSAT service health check failed:', error);
            fail();
        }
    };

    refresh();
    window.setInterval(refresh, 5 * 60 * 1000);
})();
