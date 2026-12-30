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
    // Use the active location values rendered directly into this card by PHP.
    // The forecast centre must not depend on the separate Satellite map element.
    const latitude = Number(card.dataset.latitude);
    const longitude = Number(card.dataset.longitude);
    const locationName = card.dataset.locationName || 'Selected location';
    const GRID_SIZE = 7;
    const GRID_STEP = 0.3;
    const THRESHOLD_MM = 0.2;
    let forecasts = [];
    let animationStartedAt = 0;
    let lastAnimationPaint = 0;
    let landBase = null;
    let mapScene = null;
    let zoom = 1, panX = 0, panY = 0;
    const pointers = new Map();
    let pinchStart = null;

    function applyMapTransform() {
        if (!mapScene) return;
        mapScene.style.transform = 'translate(' + panX + 'px,' + panY + 'px) scale(' + zoom + ')';
        const level = card.querySelector('[data-ifs-zoom-level]');
        if (level) level.textContent = Math.round(zoom * 100) + '%';
    }

    function bindMapControls() {
        const wrap = map.closest('.ifs-nowcast-map-wrap');
        if (!wrap || wrap.dataset.zoomBound) return;
        wrap.dataset.zoomBound = '1';
        const changeZoom = delta => {
            const next = Math.max(1, Math.min(4, zoom + delta));
            const ratio = next / zoom;
            const rect = map.getBoundingClientRect();
            const cx = rect.width / 2, cy = rect.height / 2;
            panX = cx - (cx - panX) * ratio;
            panY = cy - (cy - panY) * ratio;
            zoom = next;
            applyMapTransform();
        };
        wrap.querySelector('[data-ifs-zoom-in]')?.addEventListener('click', () => changeZoom(0.5));
        wrap.querySelector('[data-ifs-zoom-out]')?.addEventListener('click', () => changeZoom(-0.5));
        wrap.querySelector('[data-ifs-zoom-reset]')?.addEventListener('click', () => {
            zoom = 1; panX = 0; panY = 0; applyMapTransform();
        });
        map.addEventListener('wheel', event => {
            event.preventDefault();
            changeZoom(event.deltaY < 0 ? 0.25 : -0.25);
        }, {passive:false});
        map.addEventListener('pointerdown', event => {
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            map.setPointerCapture(event.pointerId);
            pointers.set(event.pointerId, {x:event.clientX,y:event.clientY});
            if (pointers.size === 2) {
                const pts = Array.from(pointers.values());
                pinchStart = {distance:Math.hypot(pts[0].x-pts[1].x,pts[0].y-pts[1].y),zoom:zoom};
            }
        });
        map.addEventListener('pointermove', event => {
            if (!pointers.has(event.pointerId)) return;
            const previous = pointers.get(event.pointerId);
            pointers.set(event.pointerId,{x:event.clientX,y:event.clientY});
            if (pointers.size >= 2) {
                const pts = Array.from(pointers.values());
                const distance = Math.hypot(pts[0].x-pts[1].x,pts[0].y-pts[1].y);
                if (pinchStart && pinchStart.distance > 0) {
                    const next = Math.max(1,Math.min(4,pinchStart.zoom*distance/pinchStart.distance));
                    const ratio = next/zoom;
                    const rect = map.getBoundingClientRect();
                    const cx = (pts[0].x+pts[1].x)/2-rect.left;
                    const cy = (pts[0].y+pts[1].y)/2-rect.top;
                    panX = cx-(cx-panX)*ratio; panY = cy-(cy-panY)*ratio;
                    zoom = next; applyMapTransform();
                }
            } else {
                panX += event.clientX-previous.x; panY += event.clientY-previous.y; applyMapTransform();
            }
        });
        const end = event => { pointers.delete(event.pointerId); if (pointers.size < 2) pinchStart = null; };
        map.addEventListener('pointerup',end);
        map.addEventListener('pointercancel',end);
        map.addEventListener('lostpointercapture',end);
    }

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
        status.textContent = 'CHECKING';
        status.className = 'gaugeiq-weather-map-server-status is-checking';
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
        animationStartedAt = 0;
        window.requestAnimationFrame(animate);
        status.textContent = 'ONLINE';
        status.className = 'gaugeiq-weather-map-server-status is-online';
        status.dataset.state = 'ready';
        card.querySelector('[data-ifs-model-run]').textContent = 'MODEL INITIALISATION · ' + fmtTime(new Date(referenceTimes[0] + 'Z'));
    }

    function centrePoint(hour) {
        return forecasts[hour].points[24];
    }

    function interpolatedFrame(position) {
        const lower = Math.max(0, Math.min(forecasts.length - 1, Math.floor(position)));
        const upper = Math.min(forecasts.length - 1, lower + 1);
        const fraction = Math.max(0, Math.min(1, position - lower));
        return { points: forecasts[lower].points.map((point, index) => {
            const next = forecasts[upper].points[index];
            const mix = key => point[key] === null || next[key] === null ? (point[key] ?? next[key]) : point[key] + (next[key] - point[key]) * fraction;
            return { ...point, precipitation: mix('precipitation'), probability: mix('probability'), windSpeed: mix('windSpeed'), windDirection: mix('windDirection') };
        }) };
    }


    function drawRainField(frame) {
        const canvas = document.createElement('canvas');
        canvas.className = 'ifs-rain-field';
        canvas.width = 360;
        canvas.height = 360;
        canvas.setAttribute('aria-hidden', 'true');
        const context = canvas.getContext('2d', { alpha: true });
        const image = context.createImageData(360, 360);
        const pixels = image.data;
        const cellSpacing = 54.6;
        const origin = 180 - 3 * cellSpacing;
        const colour = amount => {
            if (amount < THRESHOLD_MM) return [0, 0, 0, 0];
            if (amount < 1) return [20, 105, 255, 190];
            if (amount < 2) return [0, 215, 255, 205];
            if (amount < 4) return [20, 220, 115, 215];
            if (amount < 8) return [250, 225, 35, 225];
            if (amount < 12) return [255, 135, 25, 235];
            if (amount < 20) return [245, 45, 55, 240];
            return [220, 55, 230, 238];
        };
        for (let py = 0; py < 360; py++) {
            for (let px = 0; px < 360; px++) {
                const dx = px - 180, dy = py - 180;
                if (dx * dx + dy * dy > 123 * 123) continue;
                const gx = (px - origin) / cellSpacing;
                const gy = (py - origin) / cellSpacing;
                if (gx < 0 || gy < 0 || gx > 6 || gy > 6) continue;
                const x0 = Math.min(5, Math.floor(gx)), y0 = Math.min(5, Math.floor(gy));
                const fx = gx - x0, fy = gy - y0;
                const at = (x, y) => Math.max(0, frame.points[y * GRID_SIZE + x].precipitation || 0);
                const top = at(x0, y0) * (1 - fx) + at(x0 + 1, y0) * fx;
                const bottom = at(x0, y0 + 1) * (1 - fx) + at(x0 + 1, y0 + 1) * fx;
                const amount = top * (1 - fy) + bottom * fy;
                const rgba = colour(amount);
                const offset = (py * 360 + px) * 4;
                pixels[offset] = rgba[0];
                pixels[offset + 1] = rgba[1];
                pixels[offset + 2] = rgba[2];
                pixels[offset + 3] = rgba[3];
            }
        }
        context.putImageData(image, 0, 0);
        return canvas;
    }

    function drawLandBase() {
        const layer = document.createElement('div');
        layer.className = 'ifs-map-tiles';
        layer.setAttribute('aria-hidden', 'true');
        const zoom = 9;
        // Match GaugeIQ's main satellite map: the 2016 Sentinel-2 Cloudless
        // mosaic served by EOX through WMS (same source, projection and attribution).
        const mapWidth = map.clientWidth || 360;
        const mapHeight = map.clientHeight || mapWidth;
        const baseScaleX = mapWidth / 360;
        const baseScaleY = mapHeight / 360;
        const latitudeScale = Math.max(0.2, Math.cos(latitude * Math.PI / 180));
        const mapScale = String(2 * latitudeScale);
        layer.style.setProperty('--ifs-map-scale-x', mapScale);
        layer.style.setProperty('--ifs-map-scale-y', mapScale);
        const count = 2 ** zoom;
        const earthRadius = 6378137;
        const halfWorld = Math.PI * earthRadius;
        const latRad = Math.max(-85.0511, Math.min(85.0511, latitude)) * Math.PI / 180;
        const worldX = (longitude + 180) / 360 * count * 256;
        const worldY = (1 - Math.asinh(Math.tan(latRad)) / Math.PI) / 2 * count * 256;
        const tileX = Math.floor(worldX / 256);
        const tileY = Math.floor(worldY / 256);
        for (let y = tileY - 1; y <= tileY + 1; y++) {
            if (y < 0 || y >= count) continue;
            for (let x = tileX - 1; x <= tileX + 1; x++) {
                const wrappedX = (x % count + count) % count;
                const minX = (wrappedX / count) * 2 * halfWorld - halfWorld;
                const maxX = ((wrappedX + 1) / count) * 2 * halfWorld - halfWorld;
                const maxY = halfWorld - (y / count) * 2 * halfWorld;
                const minY = halfWorld - ((y + 1) / count) * 2 * halfWorld;
                const bbox = [minX, minY, maxX, maxY].join(',');
                const tile = document.createElement('img');
                tile.alt = '';
                tile.loading = 'eager';
                tile.decoding = 'async';
                tile.referrerPolicy = 'no-referrer';
                tile.src = 'https://tiles.maps.eox.at/wms?FORMAT=image%2Fjpeg&TRANSPARENT=FALSE&VERSION=1.1.1&SERVICE=WMS&REQUEST=GetMap&LAYERS=s2cloudless_3857&STYLES=&SRS=EPSG%3A3857&WIDTH=512&HEIGHT=512&BBOX=' + encodeURIComponent(bbox);
                tile.style.width = (256 * baseScaleX) + 'px';
                tile.style.height = (256 * baseScaleY) + 'px';
                tile.style.left = (x * 256 - worldX + 180) * baseScaleX + 'px';
                tile.style.top = (y * 256 - worldY + 180) * baseScaleY + 'px';
                layer.append(tile);
            }
        }
        const attribution = document.createElement('a');
        attribution.className = 'ifs-map-attribution';
        attribution.href = 'https://cloudless.eox.at/';
        attribution.target = '_blank';
        attribution.rel = 'noopener noreferrer';
        attribution.textContent = 'EOX · Sentinel-2 Cloudless';
        layer.append(attribution);
        return layer;
    }

    function renderMap(position) {
        const frame = interpolatedFrame(position);
        const ns = 'http://www.w3.org/2000/svg';
        const make = (tag, attrs) => {
            const node = document.createElementNS(ns, tag);
            Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, String(value)));
            return node;
        };
        map.replaceChildren();
        mapScene = document.createElement('div');
        mapScene.className = 'ifs-map-scene';
        if (!landBase) landBase = drawLandBase();
        mapScene.append(landBase);
        const svg = make('svg', { viewBox: '0 0 360 360', role: 'img', 'aria-label': 'ECMWF IFS model precipitation forecast around ' + locationName });
        svg.append(make('circle', { cx: 180, cy: 180, r: 123, class: 'ifs-range-ring' }));
        [41, 82, 123].forEach((radius, index) => {
            svg.append(make('circle', { cx: 180, cy: 180, r: radius, class: 'ifs-range-ring' }));
            const label = make('text', { x: 185, y: 180 - radius + 13, class: 'ifs-range-label' });
            label.textContent = (index + 1) * 25 + ' km';
            svg.append(label);
        });
        mapScene.append(drawRainField(frame));
        if (!frame.points.some(point => (point.precipitation || 0) >= THRESHOLD_MM)) {
            const noRain = make('text', { x: 180, y: 215, class: 'ifs-no-rain-label', 'text-anchor': 'middle' });
            noRain.textContent = 'NO MODELLED RAIN';
            svg.append(noRain);
        }
        svg.append(make('circle', { cx: 180, cy: 180, r: 5, class: 'ifs-location-dot' }));
        const currentRain = rainCentroidAt(position);
        const nextRain = rainCentroidAt(Math.min(3, position + 0.15));
        if (currentRain && nextRain) {
            const dx = nextRain.x - currentRain.x;
            const dy = nextRain.y - currentRain.y;
            const length = Math.hypot(dx, dy);
            if (length > 0.08) {
                const x1 = 180 + (currentRain.x - 3) * 54.6;
                const y1 = 180 + (currentRain.y - 3) * 54.6;
                const x2 = x1 + dx / length * 34;
                const y2 = y1 + dy / length * 34;
                svg.append(make('line', { x1, y1, x2, y2, class: 'ifs-wind-vector' }));
                svg.append(make('path', { d: 'M ' + (x2 - 5) + ' ' + (y2 - 2) + ' L ' + x2 + ' ' + y2 + ' L ' + (x2 - 2) + ' ' + (y2 + 5), class: 'ifs-wind-arrow' }));
            }
        } else {
            const centre = frame.points[24];
            if (centre.windSpeed !== null && centre.windDirection !== null) {
                const angle = (centre.windDirection + 90) * Math.PI / 180;
                const x2 = 180 + Math.cos(angle) * 34;
                const y2 = 180 + Math.sin(angle) * 34;
                svg.append(make('line', { x1: 180, y1: 180, x2, y2, class: 'ifs-wind-vector' }));
                svg.append(make('path', { d: 'M ' + (x2 - 5) + ' ' + (y2 - 2) + ' L ' + x2 + ' ' + y2 + ' L ' + (x2 - 2) + ' ' + (y2 + 5), class: 'ifs-wind-arrow' }));
            }
        }
        mapScene.append(svg);
        map.append(mapScene);
        applyMapTransform();
        bindMapControls();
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

    function rainCentroidAt(position) {
        const frame = interpolatedFrame(position);
        let weight = 0, x = 0, y = 0;
        frame.points.forEach(point => {
            const amount = Math.max(0, point.precipitation || 0);
            if (amount >= THRESHOLD_MM) { weight += amount; x += point.x * amount; y += point.y * amount; }
        });
        return weight ? { x: x / weight, y: y / weight } : null;
    }

    function deriveMotion() {
        const centres = forecasts.map((frame, index) => rainCentroid(index));
        for (let i = 1; i < centres.length; i++) {
            if (centres[i] && centres[i - 1]) {
                const dx = (centres[i].x - centres[i - 1].x) * 33.4;
                const dy = (centres[i].y - centres[i - 1].y) * 33.4;
                const speed = Math.hypot(dx, dy);
                if (speed > 0.5) return Math.round(speed) + ' km/h estimated centroid motion';
            }
        }
        const wind = centrePoint(0);
        return wind.windSpeed === null ? 'Insufficient movement data' : Math.round(wind.windSpeed) + ' km/h modelled 10 m wind';
    }

    function renderMetrics() {
        const centre = forecasts.map((frame, i) => ({ time: frame.time, ...centrePoint(i) }));
        const metrics = card.querySelector('.ifs-nowcast-metrics');
        const motionLabel = motion.parentElement.querySelector('.ifs-metric-label');
        const noRainForecast = forecasts.length > 0 && forecasts.every(frame =>
            frame.points.every(point => point.precipitation !== null && point.precipitation < THRESHOLD_MM)
        );
        metrics.classList.toggle('is-no-rain', noRainForecast);
        if (noRainForecast) {
            motionLabel.textContent = 'NO RAIN FORECASTED';
            motion.textContent = '';
            return;
        }
        motionLabel.textContent = 'Storm motion';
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
        const peakFrame = forecasts.reduce((best, frame) => {
            const amount = Math.max(...frame.points.map(point => point.precipitation || 0));
            return !best || amount > best.amount ? { frame, amount } : best;
        }, null);
        timeline.replaceChildren();
        const label = document.createElement('span');
        label.className = 'ifs-peak-label';
        label.textContent = peakFrame && peakFrame.amount >= THRESHOLD_MM ? 'EXPECTED RAIN PEAK · ' + fmtTime(peakFrame.frame.time) : 'NO SIGNIFICANT RAIN PEAK IN FORECAST WINDOW';
        const amount = document.createElement('strong');
        amount.className = 'ifs-peak-amount';
        amount.textContent = peakFrame && peakFrame.amount >= THRESHOLD_MM ? peakFrame.amount.toFixed(1) + ' mm/h modelled maximum' : 'Below ' + THRESHOLD_MM.toFixed(1) + ' mm/h threshold';
        timeline.append(label, amount);
    }

    function render() {
        renderMap(0);
        renderTimeline();
        renderMetrics();
    }

    function animate(timestamp) {
        if (document.hidden || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            window.requestAnimationFrame(animate);
            return;
        }
        if (!animationStartedAt) animationStartedAt = timestamp;
        if (timestamp - lastAnimationPaint >= 100) {
            const position = ((timestamp - animationStartedAt) % 24000) / 24000 * 3;
            renderMap(position);
            lastAnimationPaint = timestamp;
        }
        window.requestAnimationFrame(animate);
    }

    loadForecast().catch(error => {
        status.textContent = 'OFFLINE';
        status.className = 'gaugeiq-weather-map-server-status is-offline';
        status.dataset.state = 'error';
        map.textContent = error.message + ' No satellite or observed-feed fallback is used.';
        [arrival, peak, probability, clearing, motion].forEach(node => { node.textContent = 'Unavailable'; });
    });
})();
