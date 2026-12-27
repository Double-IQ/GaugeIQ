(() => {
    'use strict';

    const card = document.getElementById('ecmwfIfsNowcast');
    if (!card) return;

    const map = card.querySelector('[data-ifs-map]');
    const status = card.querySelector('[data-ifs-status]');
    const timeline = card.querySelector('[data-ifs-timeline]');
    const arrival = card.querySelector('[data-ifs-arrival]');
    const peak = card.querySelector('[data-ifs-peak]');
    const probability = card.querySelector('[data-ifs-probability]');
    const clearing = card.querySelector('[data-ifs-clearing]');
    const motion = card.querySelector('[data-ifs-motion]');
    const location = document.getElementById('map');
    const latitude = Number(location?.dataset.latitude);
    const longitude = Number(location?.dataset.longitude);
    const locationName = location?.dataset.locationName || 'Selected location';
    const GRID_SIZE = 7;
    const GRID_STEP = 0.08;
    const THRESHOLD_MM = 0.2;
    let forecasts = [];
    let selectedHour = 0;

    const safe = value => Number.isFinite(Number(value)) ? Number(value) : null;
    const fmtTime = value => value ? new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' }).format(value) : '—';
    const fmtAmount = value => value === null ? '—' : value.toFixed(1) + ' mm';

    function buildCoordinates() {
        const lats = [], lons = [];
        for (let y = 0; y < GRID_SIZE; y++) {
            for (let x = 0; x < GRID_SIZE; x++) {
                lats.push(latitude + (y - 3) * GRID_STEP);
                lons.push(longitude + (x - 3) * GRID_STEP / Math.max(0.2, Math.cos(latitude * Math.PI / 180)));
            }
        }
        return { lats, lons };
    }

    async function loadForecast() {
        if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
            throw new Error('The selected location coordinates are unavailable.');
        }
        status.textContent = 'CONNECTING TO ECMWF IFS…';
        status.dataset.state = 'loading';
        const coords = buildCoordinates();
        const params = new URLSearchParams({
            latitude: coords.lats.join(','),
            longitude: coords.lons.join(','),
            hourly: 'precipitation,precipitation_probability,wind_speed_10m,wind_direction_10m',
            models: 'ecmwf_ifs',
            forecast_hours: '4',
            timezone: 'UTC'
        });
        const response = await fetch('https://api.open-meteo.com/v1/forecast?' + params.toString(), {
            method: 'GET',
            mode: 'cors',
            credentials: 'omit',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        });
        if (!response.ok) throw new Error('ECMWF IFS service returned HTTP ' + response.status + '.');
        const payload = await response.json();
        const points = Array.isArray(payload) ? payload : [payload];
        if (points.length !== GRID_SIZE * GRID_SIZE) throw new Error('ECMWF IFS returned an incomplete forecast grid.');
        const referenceTimes = points[0]?.hourly?.time || [];
        if (referenceTimes.length < 4) throw new Error('ECMWF IFS did not return the four required forecast frames.');
        forecasts = referenceTimes.slice(0, 4).map((time, hour) => ({
            time: new Date(time + (time.endsWith('Z') ? '' : 'Z')),
            points: points.map((point, index) => {
                const h = point.hourly || {};
                const value = key => safe(h[key]?.[hour]);
                return {
                    x: index % GRID_SIZE,
                    y: Math.floor(index / GRID_SIZE),
                    precipitation: value('precipitation'),
                    probability: value('precipitation_probability'),
                    windSpeed: value('wind_speed_10m'),
                    windDirection: value('wind_direction_10m')
                };
            })
        }));
        render();
        status.textContent = 'ECMWF IFS HRES · 9 KM · ' + fmtTime(new Date());
        status.dataset.state = 'ready';
        card.querySelector('[data-ifs-model-run]').textContent = 'FORECAST INITIALISATION · ' + fmtTime(new Date(referenceTimes[0] + 'Z'));
    }

    function centrePoint(hour) {
        return forecasts[hour].points[24];
    }

    function renderMap(hour) {
        const frame = forecasts[hour];
        const ns = 'http://www.w3.org/2000/svg';
        const make = (tag, attrs) => {
            const node = document.createElementNS(ns, tag);
            Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, String(value)));
            return node;
        };
        map.replaceChildren();
        const svg = make('svg', { viewBox: '0 0 360 360', role: 'img', 'aria-label': 'ECMWF IFS model precipitation forecast around ' + locationName });
        svg.append(make('circle', { cx: 180, cy: 180, r: 154, class: 'ifs-range-ring' }));
        [52, 103, 154].forEach((radius, index) => {
            svg.append(make('circle', { cx: 180, cy: 180, r: radius, class: 'ifs-range-ring' }));
            const label = make('text', { x: 185, y: 180 - radius + 13, class: 'ifs-range-label' });
            label.textContent = (index + 1) * 10 + ' km';
            svg.append(label);
        });
        frame.points.forEach(point => {
            const cx = 180 + (point.x - 3) * 25;
            const cy = 180 + (point.y - 3) * 25;
            const amount = Math.max(0, point.precipitation || 0);
            if (amount >= 0.05) {
                const radius = Math.min(14, 4 + Math.sqrt(amount) * 4);
                const dot = make('circle', { cx, cy, r: radius, class: 'ifs-rain-dot', 'data-intensity': amount >= 8 ? 'extreme' : amount >= 4 ? 'heavy' : amount >= 1 ? 'moderate' : 'light' });
                dot.setAttribute('aria-label', amount.toFixed(1) + ' millimetres');
                svg.append(dot);
            }
        });
        svg.append(make('circle', { cx: 180, cy: 180, r: 5, class: 'ifs-location-dot' }));
        const currentRain = rainCentroid(hour);
        const nextRain = hour < 3 ? rainCentroid(hour + 1) : rainCentroid(hour - 1);
        if (currentRain && nextRain) {
            const direction = hour < 3 ? 1 : -1;
            const dx = (nextRain.x - currentRain.x) * direction;
            const dy = (nextRain.y - currentRain.y) * direction;
            const length = Math.hypot(dx, dy);
            if (length > 0.08) {
                const x1 = 180 + (currentRain.x - 3) * 25;
                const y1 = 180 + (currentRain.y - 3) * 25;
                const x2 = x1 + dx / length * 34;
                const y2 = y1 + dy / length * 34;
                svg.append(make('line', { x1, y1, x2, y2, class: 'ifs-wind-vector' }));
                svg.append(make('path', { d: 'M ' + (x2 - 5) + ' ' + (y2 - 2) + ' L ' + x2 + ' ' + y2 + ' L ' + (x2 - 2) + ' ' + (y2 + 5), class: 'ifs-wind-arrow' }));
            }
        } else {
            const centre = centrePoint(hour);
            if (centre.windSpeed !== null && centre.windDirection !== null) {
                const angle = (centre.windDirection + 90) * Math.PI / 180;
                const x2 = 180 + Math.cos(angle) * 34;
                const y2 = 180 + Math.sin(angle) * 34;
                svg.append(make('line', { x1: 180, y1: 180, x2, y2, class: 'ifs-wind-vector' }));
                svg.append(make('path', { d: 'M ' + (x2 - 5) + ' ' + (y2 - 2) + ' L ' + x2 + ' ' + y2 + ' L ' + (x2 - 2) + ' ' + (y2 + 5), class: 'ifs-wind-arrow' }));
            }
        }
        map.append(svg);
    }

    function rainCentroid(hour) {
        const frame = forecasts[hour];
        if (!frame) return null;
        let weight = 0, x = 0, y = 0;
        frame.points.forEach(point => {
            const amount = Math.max(0, point.precipitation || 0);
            if (amount >= THRESHOLD_MM) {
                weight += amount;
                x += point.x * amount;
                y += point.y * amount;
            }
        });
        return weight ? { x: x / weight, y: y / weight } : null;
    }

    function deriveMotion() {
        const centres = forecasts.map((frame, index) => rainCentroid(index));
        for (let i = 1; i < centres.length; i++) {
            if (centres[i] && centres[i - 1]) {
                const dx = (centres[i].x - centres[i - 1].x) * 9;
                const dy = (centres[i].y - centres[i - 1].y) * 9;
                const speed = Math.hypot(dx, dy);
                if (speed > 0.5) return Math.round(speed) + ' km/h estimated centroid motion';
            }
        }
        const wind = centrePoint(selectedHour);
        return wind.windSpeed === null ? 'Insufficient movement data' : Math.round(wind.windSpeed) + ' km/h modelled 10 m wind';
    }

    function renderMetrics() {
        const centre = forecasts.map((frame, i) => ({ time: frame.time, ...centrePoint(i) }));
        const wet = centre.filter(item => (item.precipitation || 0) >= THRESHOLD_MM);
        const firstWet = centre.findIndex(item => (item.precipitation || 0) >= THRESHOLD_MM);
        const peakItem = centre.reduce((best, item) => (item.precipitation || 0) > (best.precipitation || 0) ? item : best, centre[0]);
        const lastWet = wet.length ? centre.indexOf(wet[wet.length - 1]) : -1;
        arrival.textContent = firstWet < 0 ? 'None in 3h' : firstWet === 0 ? 'Now / ongoing' : 'About ' + firstWet + 'h';
        peak.textContent = fmtAmount(peakItem.precipitation);
        probability.textContent = centre[0].probability === null ? 'Unavailable' : Math.round(centre[0].probability) + '%';
        clearing.textContent = lastWet < 0 || lastWet === 3 ? 'Not within 3h' : 'About ' + (lastWet + 1) + 'h';
        motion.textContent = deriveMotion();
    }

    function renderTimeline() {
        timeline.replaceChildren();
        forecasts.forEach((frame, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ifs-timeline-step' + (index === selectedHour ? ' is-active' : '');
            button.setAttribute('aria-pressed', index === selectedHour ? 'true' : 'false');
            const label = document.createElement('span');
            label.textContent = index === 0 ? 'Now' : '+' + index + 'h';
            const time = document.createElement('small');
            time.textContent = fmtTime(frame.time);
            button.append(label, time);
            button.addEventListener('click', () => {
                selectedHour = index;
                render();
            });
            timeline.append(button);
        });
    }

    function render() {
        renderMap(selectedHour);
        renderTimeline();
        renderMetrics();
    }

    loadForecast().catch(error => {
        status.textContent = 'IFS FORECAST UNAVAILABLE';
        status.dataset.state = 'error';
        map.textContent = error.message + ' No satellite or observed-feed fallback is used.';
        [arrival, peak, probability, clearing, motion].forEach(node => { node.textContent = 'Unavailable'; });
    });
})();
