(() => {
    'use strict';
    // Each footer reports only the markup and network resources belonging to
    // its own card. Resource Timing is visit-scoped and includes cached bodies.
    const byteLength = value => window.TextEncoder
        ? new TextEncoder().encode(value).length
        : new Blob([value]).size;
    const formatBytes = bytes => !Number.isFinite(bytes) || bytes <= 0 ? '0 KB'
        : bytes >= 1024 * 1024 ? (bytes / (1024 * 1024)).toFixed(2) + ' MB'
        : (bytes / 1024).toFixed(1) + ' KB';

    const cards = {
        weather: { selector: '.temperature-summary-card', output: ['weatherDataUsage'] },
        radar: { selector: '.rainfall-radar-card', output: ['radarDataUsage'] },
        'weather-map': { selector: '#weatherMapView', output: ['weatherMapDataUsage'] },
        moon: { selector: '#moonHudCard', output: ['moonCardDataUsage'] },
        tide: { selector: '#tideHud', output: ['moonTideDataUsage'] }
    };
    const payload = {};
    Object.entries(cards).forEach(([key, card]) => {
        const element = document.querySelector(card.selector);
        if (!element) return;
        const clone = element.cloneNode(true);
        clone.querySelectorAll('.data-usage-footer').forEach(node => node.remove());
        payload[key] = byteLength(clone.outerHTML);
    });

    const network = {
        'weather-map': { downloaded: 0, cached: 0, seen: new Set() },
        moon: { downloaded: 0, cached: 0, seen: new Set() },
        tide: { downloaded: 0, cached: 0, seen: new Set() }
    };
    const pageNetwork = { downloaded: 0, cached: 0, seen: new Set() };

    const accountPageEntry = entry => {
        const identity = entry.name + '|' + entry.startTime;
        if (pageNetwork.seen.has(identity)) return;
        pageNetwork.seen.add(identity);
        const transfer = Number(entry.transferSize) || 0;
        const body = Number(entry.encodedBodySize) || 0;
        if (transfer > 0) pageNetwork.downloaded += transfer;
        else if (body > 0) pageNetwork.cached += body;
    };

    const classify = rawUrl => {
        let url;
        try { url = new URL(rawUrl, window.location.href); }
        catch { return null; }
        const path = url.pathname;
        if (path.endsWith('/api/weather-map-tile.php') ||
            path.endsWith('/api/weather-map-observation-tile.php')) return 'weather-map';
        if (path.endsWith('/api/tides.php') ||
            (path.endsWith('/api/open-meteo-proxy.php') && url.searchParams.get('endpoint') === 'marine')) return 'tide';
        if (path.endsWith('/assets/moon-lroc-2k.jpg')) return 'moon';
        return null;
    };

    const consume = entries => {
        entries.forEach(entry => {
            accountPageEntry(entry);
            const key = classify(entry.name);
            if (!key) return;
            const identity = entry.name + '|' + entry.startTime;
            if (network[key].seen.has(identity)) return;
            network[key].seen.add(identity);
            const transfer = Number(entry.transferSize) || 0;
            const body = Number(entry.encodedBodySize) || 0;
            if (transfer > 0) network[key].downloaded += transfer;
            else if (body > 0) network[key].cached += body;
        });
        render();
    };

    function render() {
        Object.entries(cards).forEach(([key, card]) => {
            const nodes = card.output.map(id => document.getElementById(id)).filter(Boolean);
            if (!nodes.length) return;
            const pageText = '~' + formatBytes(payload[key] || 0) + ' page data';
            let value;
            if (key === 'weather') {
                value = 'TOTAL PAGE · ' + formatBytes(pageNetwork.downloaded) + ' downloaded'
                    + (pageNetwork.cached ? ' · ' + formatBytes(pageNetwork.cached) + ' cached' : '');
            } else if (network[key]) {
                const stats = network[key];
                const downloadLabel = key === 'weather-map' ? 'tiles downloaded' : 'downloaded';
                value = pageText + ' · ' + formatBytes(stats.downloaded) + ' ' + downloadLabel
                    + (stats.cached ? ' · ' + formatBytes(stats.cached) + ' cached' : '');
            } else {
                value = key === 'radar' ? pageText : pageText + ' · included in dashboard load';
            }
            nodes.forEach(node => { node.textContent = value; });
        });
    }

    if (window.performance && performance.getEntriesByType) {
        const navigationEntries = performance.getEntriesByType('navigation');
        navigationEntries.forEach(accountPageEntry);
        consume(performance.getEntriesByType('resource'));
        if ('PerformanceObserver' in window) {
            try {
                const observer = new PerformanceObserver(list => consume(list.getEntries()));
                observer.observe({ type: 'resource', buffered: true });
            } catch { /* Keep the initial Resource Timing snapshot. */ }
        }
    }
    render();
})();
