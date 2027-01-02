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
    // Use the active location values rendered directly into this card by PHP.
    // The forecast centre must not depend on the separate Satellite map element.
    const latitude = Number(card.dataset.latitude);
    const longitude = Number(card.dataset.longitude);
    const locationName = card.dataset.locationName || 'Selected location';
    const GRID_SIZE = 7;
    const GRID_STEP = 0.3;
    const THRESHOLD_MM = 0.2;
    // This exact backend radius is rendered from the selected location's admin alert preference.
    const ALERT_ZONE_RADIUS_KM = Math.max(0, Number(card.dataset.alertRadiusKm ?? 33.4));
    const zonePoints = forecasts => forecasts.points.filter(point => {
        const pointLatitude = latitude + (point.y - 3) * GRID_STEP;
        const pointLongitude = longitude + (point.x - 3) * GRID_STEP / Math.max(0.2, Math.cos(latitude * Math.PI / 180));
        const toRadians = degrees => degrees * Math.PI / 180;
        const dLat = toRadians(pointLatitude - latitude);
        const dLon = toRadians(pointLongitude - longitude);
        const a = Math.sin(dLat / 2) ** 2 + Math.cos(toRadians(latitude)) * Math.cos(toRadians(pointLatitude)) * Math.sin(dLon / 2) ** 2;
        const distanceKm = 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
        return distanceKm <= ALERT_ZONE_RADIUS_KM + 0.05;
    });
    let forecasts = [];
    let animationStartedAt = 0;
    let lastAnimationPaint = 0;
    let landBase = null;
    let mapScene = null;
    let mapLoadingLabel = null;
    const BASE_TILE_ZOOM = 7;
    const MIN_TILE_ZOOM = 7;
    const MAX_TILE_ZOOM = 12;
    let tileZoom = BASE_TILE_ZOOM;
    let mapCenterX = null, mapCenterY = null;
    let currentPosition = 0;
    const pointers = new Map();
    let pinchStart = null;

    function worldSize(level = tileZoom) { return 256 * (2 ** level); }
    function project(latitudeValue, longitudeValue, level = tileZoom) {
        const size = worldSize(level);
        const lat = Math.max(-85.05112878, Math.min(85.05112878, latitudeValue)) * Math.PI / 180;
        return {
            x: (longitudeValue + 180) / 360 * size,
            y: (1 - Math.asinh(Math.tan(lat)) / Math.PI) / 2 * size
        };
    }
    function unproject(x, y, level = tileZoom) {
        const size = worldSize(level);
        const longitudeValue = x / size * 360 - 180;
        const n = Math.PI - 2 * Math.PI * y / size;
        return { latitude: 180 / Math.PI * Math.atan(Math.sinh(n)), longitude: longitudeValue };
    }
    function ensureMapCentre() {
        if (mapCenterX !== null && mapCenterY !== null) return;
        const centre = project(latitude, longitude);
        mapCenterX = centre.x;
        mapCenterY = centre.y;
    }
    function refreshMapView() {
        ensureMapCentre();
        landBase = drawLandBase();
        renderMap(currentPosition);
    }
    function bindMapControls() {
        const wrap = map.closest('.ifs-nowcast-map-wrap');
        if (!wrap || wrap.dataset.zoomBound) return;
        wrap.dataset.zoomBound = '1';
        const changeZoom = delta => {
            const next = Math.max(MIN_TILE_ZOOM, Math.min(MAX_TILE_ZOOM, tileZoom + delta));
            if (next === tileZoom) return;
            const factor = 2 ** (next - tileZoom);
            mapCenterX *= factor;
            mapCenterY *= factor;
            tileZoom = next;
            refreshMapView();
        };
        wrap.querySelector('[data-ifs-zoom-in]')?.addEventListener('click', () => changeZoom(1));
        wrap.querySelector('[data-ifs-zoom-out]')?.addEventListener('click', () => changeZoom(-1));
        wrap.querySelector('[data-ifs-zoom-reset]')?.addEventListener('click', () => {
            tileZoom = BASE_TILE_ZOOM;
            const centre = project(latitude, longitude);
            mapCenterX = centre.x; mapCenterY = centre.y;
            refreshMapView();
        });
        map.addEventListener('wheel', event => {
            event.preventDefault();
            changeZoom(event.deltaY < 0 ? 1 : -1);
        }, { passive:false });
        map.addEventListener('pointerdown', event => {
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            map.setPointerCapture(event.pointerId);
            pointers.set(event.pointerId, { x:event.clientX, y:event.clientY });
            if (pointers.size === 2) {
                const pts = Array.from(pointers.values());
                pinchStart = { distance:Math.hypot(pts[0].x-pts[1].x,pts[0].y-pts[1].y), zoom:tileZoom };
            }
        });
        map.addEventListener('pointermove', event => {
            if (!pointers.has(event.pointerId)) return;
            const previous = pointers.get(event.pointerId);
            pointers.set(event.pointerId, { x:event.clientX, y:event.clientY });
            if (pointers.size >= 2 && pinchStart && pinchStart.distance > 0) {
                const pts = Array.from(pointers.values());
                const distance = Math.hypot(pts[0].x-pts[1].x,pts[0].y-pts[1].y);
                const next = Math.max(MIN_TILE_ZOOM, Math.min(MAX_TILE_ZOOM, Math.round(pinchStart.zoom + Math.log2(distance / pinchStart.distance))));
                if (next !== tileZoom) {
                    const factor = 2 ** (next - tileZoom);
                    mapCenterX *= factor; mapCenterY *= factor; tileZoom = next;
                }
                refreshMapView();
            } else if (pointers.size === 1) {
                ensureMapCentre();
                mapCenterX -= event.clientX - previous.x;
                mapCenterY -= event.clientY - previous.y;
                refreshMapView();
            }
        });
        const end = event => { pointers.delete(event.pointerId); if (pointers.size < 2) pinchStart = null; };
        map.addEventListener('pointerup', end);
        map.addEventListener('pointercancel', end);
        map.addEventListener('lostpointercapture', end);
    }

    const safe = value => Number.isFinite(Number(value)) ? Number(value) : null;
    const fmtTime = value => value ? new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' }).format(value) : '—';
    const fmtModelRunTime = value => value ? new Intl.DateTimeFormat(undefined, {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
    }).format(value) : '—';
    const fmtAmount = value => value === null ? '—' : value.toFixed(1) + ' mm';

    async function updateLastModelRun() {
        const footer = card.querySelector('[data-ifs-model-run]');
        if (!footer) return;
        const cacheKey = 'gaugeiq_ecmwf_ifs_model_run_v1';
        const cacheTtlMs = 10 * 60 * 1000;
        try {
            let metadata = null;
            try {
                const cached = JSON.parse(localStorage.getItem(cacheKey) || 'null');
                if (cached && Number.isFinite(cached.timestamp) && Date.now() - cached.checkedAt < cacheTtlMs) {
                    metadata = cached;
                }
            } catch (_) {}
            if (!metadata) {
                const response = await fetch('https://api.open-meteo.com/data/ecmwf_ifs/static/meta.json', {
                    method: 'GET',
                    mode: 'cors',
                    credentials: 'omit',
                    cache: 'no-store',
                    headers: { Accept: 'application/json' }
                });
                if (!response.ok) throw new Error('ECMWF model metadata returned HTTP ' + response.status + '.');
                const payload = await response.json();
                const timestamp = Number(payload.last_run_initialisation_time);
                if (!Number.isFinite(timestamp) || timestamp <= 0) {
                    throw new Error('ECMWF model initialisation time is missing from metadata.');
                }
                metadata = { timestamp, checkedAt: Date.now() };
                try { localStorage.setItem(cacheKey, JSON.stringify(metadata)); } catch (_) {}
            }
            footer.textContent = 'Last Run : ' + fmtModelRunTime(new Date(metadata.timestamp * 1000));
            footer.title = 'ECMWF IFS model initialisation time (local time)';
        } catch (error) {
            footer.textContent = 'Last Run : unavailable';
            footer.title = 'The actual ECMWF model run time could not be retrieved.';
            console.warn('GaugeIQ ECMWF model run metadata unavailable:', error);
        }
    }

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
        updateLastModelRun();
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
        ensureMapCentre();
        const canvas = document.createElement('canvas');
        canvas.className = 'ifs-rain-field';
        canvas.width = 360; canvas.height = 360;
        canvas.setAttribute('aria-hidden', 'true');
        const context = canvas.getContext('2d', { alpha:true });
        const image = context.createImageData(360, 360);
        const pixels = image.data;
        const colour = amount => {
            if (amount < THRESHOLD_MM) return [0,0,0,0];
            if (amount < 1) return [20,105,255,190];
            if (amount < 2) return [0,215,255,205];
            if (amount < 4) return [20,220,115,215];
            if (amount < 8) return [250,225,35,225];
            if (amount < 12) return [255,135,25,235];
            if (amount < 20) return [245,45,55,240];
            return [220,55,230,238];
        };
        // Suppress isolated wet samples from the coarse 7x7 query grid.
        // A grid point contributes to the rendered field only when at least
        // one of its eight neighbours also forecasts measurable precipitation.
        const supported = frame.points.map((point, index) => {
            const x = index % GRID_SIZE;
            const y = Math.floor(index / GRID_SIZE);
            const amount = point.precipitation;
            if (amount === null || amount < THRESHOLD_MM) return 0;
            for (let dy = -1; dy <= 1; dy++) {
                for (let dx = -1; dx <= 1; dx++) {
                    if (dx === 0 && dy === 0) continue;
                    const nx = x + dx, ny = y + dy;
                    if (nx < 0 || nx >= GRID_SIZE || ny < 0 || ny >= GRID_SIZE) continue;
                    const neighbour = frame.points[ny * GRID_SIZE + nx].precipitation;
                    if (neighbour !== null && neighbour >= THRESHOLD_MM) return amount;
                }
            }
            return 0;
        });
        const screenLongitudes = Array.from({length:360}, (_,px) => unproject(mapCenterX + px - 180, mapCenterY).longitude);
        const screenLatitudes = Array.from({length:360}, (_,py) => unproject(mapCenterX, mapCenterY + py - 180).latitude);
        for (let py=0; py<360; py++) {
            for (let px=0; px<360; px++) {
                const dx=px-180, dy=py-180;
                if (dx*dx+dy*dy > 123*123) continue;
                const gx=(screenLongitudes[px]-longitude)/(GRID_STEP/Math.max(0.2,Math.cos(latitude*Math.PI/180)))+3;
                const gy=(latitude-screenLatitudes[py])/GRID_STEP+3;
                if (gx<0 || gy<0 || gx>6 || gy>6) continue;
                const x0=Math.min(5,Math.floor(gx)), y0=Math.min(5,Math.floor(gy));
                const fx=gx-x0, fy=gy-y0;
                const at=(x,y)=>Math.max(0,supported[y*GRID_SIZE+x] || 0);
                const top=at(x0,y0)*(1-fx)+at(x0+1,y0)*fx;
                const bottom=at(x0,y0+1)*(1-fx)+at(x0+1,y0+1)*fx;
                const rgba=colour(top*(1-fy)+bottom*fy);
                const offset=(py*360+px)*4;
                pixels[offset]=rgba[0]; pixels[offset+1]=rgba[1]; pixels[offset+2]=rgba[2]; pixels[offset+3]=rgba[3];
            }
        }
        context.putImageData(image,0,0);
        return canvas;
    }

    function drawLandBase() {
        ensureMapCentre();
        const layer = document.createElement('div');
        layer.className = 'ifs-map-tiles';
        layer.setAttribute('aria-hidden', 'true');
        const count = 2 ** tileZoom;
        let totalTiles = 0;
        let settledTiles = 0;
        const settleTile = () => {
            settledTiles++;
            if (settledTiles >= totalTiles) layer.dispatchEvent(new Event('tiles-ready'));
        };
        const tileX = Math.floor(mapCenterX / 256);
        const tileY = Math.floor(mapCenterY / 256);
        for (let y = tileY - 2; y <= tileY + 2; y++) {
            if (y < 0 || y >= count) continue;
            for (let x = tileX - 2; x <= tileX + 2; x++) {
                const wrappedX = (x % count + count) % count;
                const minX = (wrappedX / count) * 2 * Math.PI * 6378137 - Math.PI * 6378137;
                const maxX = ((wrappedX + 1) / count) * 2 * Math.PI * 6378137 - Math.PI * 6378137;
                const maxY = Math.PI * 6378137 - (y / count) * 2 * Math.PI * 6378137;
                const minY = Math.PI * 6378137 - ((y + 1) / count) * 2 * Math.PI * 6378137;
                const bbox = [minX, minY, maxX, maxY].join(',');
                const tile = document.createElement('img');
                totalTiles++;
                let tileDone = false;
                const finishTile = () => {
                    if (tileDone) return;
                    tileDone = true;
                    settleTile();
                };
                tile.alt = '';
                tile.loading = 'eager';
                tile.decoding = 'async';
                tile.referrerPolicy = 'no-referrer';
                const tileUrl = 'https://tiles.maps.eox.at/wms?FORMAT=image%2Fjpeg&TRANSPARENT=FALSE&VERSION=1.1.1&SERVICE=WMS&REQUEST=GetMap&LAYERS=s2cloudless_3857&STYLES=&SRS=EPSG%3A3857&WIDTH=512&HEIGHT=512&BBOX=' + encodeURIComponent(bbox);
                let tileAttempt = 0;
                let tileSettled = false;
                let tileRetryTimer = null;
                const loadTile = () => {
                    tileAttempt++;
                    tileSettled = false;
                    tile.style.visibility = 'visible';
                    tile.src = tileAttempt === 1 ? tileUrl : tileUrl + '&gq_retry=' + tileAttempt;
                    clearTimeout(tileRetryTimer);
                    tileRetryTimer = setTimeout(retryTile, 12000);
                };
                const retryTile = () => {
                    if (tileSettled) return;
                    clearTimeout(tileRetryTimer);
                    if (tileAttempt >= 4) {
                        tileSettled = true;
                        tile.style.visibility = 'hidden';
                        finishTile();
                        return;
                    }
                    const delay = [500, 1500, 3500][tileAttempt - 1];
                    tileRetryTimer = setTimeout(() => {
                        if (layer.isConnected && !tileSettled) loadTile();
                    }, delay);
                };
                tile.addEventListener('load', () => {
                    tileSettled = true;
                    clearTimeout(tileRetryTimer);
                    tile.style.visibility = 'visible';
                    tile.classList.add('is-loaded');
                    finishTile();
                });
                tile.addEventListener('error', retryTile);
                tile.style.width = '256px';
                tile.style.height = '256px';
                tile.style.left = (x * 256 - mapCenterX + 180) + 'px';
                tile.style.top = (y * 256 - mapCenterY + 180) + 'px';
                layer.append(tile);
                loadTile();
            }
        }
        if (totalTiles === 0) queueMicrotask(() => layer.dispatchEvent(new Event('tiles-ready')));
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
        currentPosition = position;
        const frame = interpolatedFrame(position);
        const ns = 'http://www.w3.org/2000/svg';
        const make = (tag, attrs) => {
            const node = document.createElementNS(ns, tag);
            Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, String(value)));
            return node;
        };
        // Keep the map scene and satellite tile images mounted between animation
        // frames. Replacing the whole map every 100ms can interrupt image loading.
        if (!mapScene) {
            mapScene = document.createElement('div');
            mapScene.className = 'ifs-map-scene';
            map.append(mapScene);
        }
        if (!mapLoadingLabel) {
            mapLoadingLabel = document.createElement('div');
            mapLoadingLabel.className = 'ifs-map-loading-label';
            mapLoadingLabel.textContent = 'Loading…';
            mapLoadingLabel.hidden = true;
            mapLoadingLabel.setAttribute('role', 'status');
            map.append(mapLoadingLabel);
        }
        // Keep tiles, rainfall canvas and SVG in one fixed 360px geographic
        // coordinate space, then scale the complete scene to the responsive
        // circular viewport. This avoids per-tile rounding/layout drift.
        const mapScale = (map.clientWidth || 360) / 360;
        Object.assign(mapScene.style, {
            width: '360px',
            height: '360px',
            left: '50%',
            top: '50%',
            right: 'auto',
            bottom: 'auto',
            transform: 'translate(-50%, -50%) scale(' + mapScale + ')',
            transformOrigin: 'center center'
        });
        if (!landBase) landBase = drawLandBase();
        const pendingLayers = Array.from(mapScene.querySelectorAll('.ifs-map-tiles:not(.is-ready)'));
        pendingLayers.forEach(layer => { if (layer !== landBase) layer.remove(); });
        const existingTiles = mapScene.querySelector('.ifs-map-tiles.is-ready');
        if (existingTiles !== landBase) {
            // Switch the map geometry to the requested zoom immediately. Do
            // not leave the previous zoom visible while the new tiles load.
            mapScene.querySelectorAll('.ifs-map-tiles').forEach(layer => {
                if (layer !== landBase) layer.remove();
            });
            mapScene.prepend(landBase);
            if (mapLoadingLabel) mapLoadingLabel.hidden = false;
            const incomingLayer = landBase;
            incomingLayer.addEventListener('tiles-ready', () => {
                if (landBase !== incomingLayer || !incomingLayer.isConnected) return;
                incomingLayer.classList.add('is-ready');
                if (mapLoadingLabel) mapLoadingLabel.hidden = true;
            }, { once:true });
        }
        const svg = make('svg', { viewBox: '0 0 360 360', role: 'img', 'aria-label': 'ECMWF IFS model precipitation forecast around ' + locationName });
        svg.append(make('circle', { cx: 180, cy: 180, r: 123, class: 'ifs-range-ring' }));
        const rangeScale = 2 ** (tileZoom - BASE_TILE_ZOOM);
        [41, 82, 123].forEach((radius, index) => {
            const distanceKm = ((index + 1) * 25) / rangeScale;
            svg.append(make('circle', { cx: 180, cy: 180, r: radius, class: 'ifs-range-ring' }));
            const label = make('text', { x: 185, y: 180 - radius + 13, class: 'ifs-range-label' });
            label.textContent = (Number.isInteger(distanceKm) ? distanceKm : Number(distanceKm.toFixed(2))) + ' km';
            svg.append(label);
        });
        const rainCanvas = drawRainField(frame);
        const existingRainCanvas = mapScene.querySelector('canvas');
        if (existingRainCanvas) existingRainCanvas.replaceWith(rainCanvas);
        else mapScene.append(rainCanvas);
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
                const currentGeo = project(latitude + (currentRain.y - 3) * GRID_STEP, longitude + (currentRain.x - 3) * GRID_STEP / Math.max(0.2, Math.cos(latitude * Math.PI / 180)));
                const nextGeo = project(latitude + (nextRain.y - 3) * GRID_STEP, longitude + (nextRain.x - 3) * GRID_STEP / Math.max(0.2, Math.cos(latitude * Math.PI / 180)));
                const x1 = currentGeo.x - mapCenterX + 180;
                const y1 = currentGeo.y - mapCenterY + 180;
                const x2 = nextGeo.x - mapCenterX + 180;
                const y2 = nextGeo.y - mapCenterY + 180;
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
        const existingSvg = mapScene.querySelector('svg');
        if (existingSvg) existingSvg.replaceWith(svg);
        else mapScene.append(svg);
        const zoomLabel = card.querySelector('[data-ifs-zoom-label]');
        if (zoomLabel) zoomLabel.textContent = 'Zoom: x' + tileZoom;
        bindMapControls();
    }

    function rainCentroidAt(position) {
        const frame = interpolatedFrame(position);
        let weight = 0, x = 0, y = 0;
        zonePoints(frame).forEach(point => {
            const amount = Math.max(0, point.precipitation || 0);
            if (amount >= THRESHOLD_MM) { weight += amount; x += point.x * amount; y += point.y * amount; }
        });
        return weight ? { x: x / weight, y: y / weight } : null;
    }

    function renderMetrics() {
        const zoneFrames = forecasts.map(frame => ({ ...frame, points: zonePoints(frame) }));
        const metrics = card.querySelector('.ifs-nowcast-metrics');
        const noRainForecast = zoneFrames.length > 0 && zoneFrames.every(frame =>
            frame.points.length > 0 && frame.points.every(point =>
                point.precipitation !== null && point.precipitation < THRESHOLD_MM
            )
        );
        metrics.classList.remove('is-no-rain');
        metrics.hidden = false;
        const firstWet = zoneFrames.findIndex(frame => frame.points.some(point => (point.precipitation || 0) >= THRESHOLD_MM));
        const peakItem = zoneFrames.reduce((best, frame, index) => {
            const amount = Math.max(0, ...frame.points.map(point => point.precipitation || 0));
            return !best || amount > best.amount ? { amount, index } : best;
        }, null);
        const lastWet = zoneFrames.reduce((last, frame, index) =>
            frame.points.some(point => (point.precipitation || 0) >= THRESHOLD_MM) ? index : last, -1);
        const currentZone = zoneFrames[0].points;
        const probabilities = currentZone.map(point => point.probability).filter(value => value !== null);
        arrival.textContent = firstWet < 0 ? 'None in 3h' : firstWet === 0 ? 'Now / ongoing' : 'About ' + firstWet + 'h';
        peak.textContent = fmtAmount(peakItem ? peakItem.amount : null);
        probability.textContent = probabilities.length ? Math.round(Math.max(...probabilities)) + '%' : 'Unavailable';
        if (clearing) clearing.textContent = lastWet < 0 || lastWet === 3 ? 'Not within 3h' : 'About ' + (lastWet + 1) + 'h';
    }

    function renderTimeline() {
        const peakFrame = forecasts.reduce((best, frame) => {
            const amount = Math.max(0, ...zonePoints(frame).map(point => point.precipitation || 0));
            return !best || amount > best.amount ? { frame, amount } : best;
        }, null);
        timeline.replaceChildren();
        const hasSignificantPeak = Boolean(peakFrame && peakFrame.amount >= THRESHOLD_MM);
        timeline.hidden = !hasSignificantPeak;
        if (!hasSignificantPeak) return;

        const label = document.createElement('span');
        label.className = 'ifs-peak-label';
        label.textContent = 'EXPECTED RAIN PEAK · ' + fmtTime(peakFrame.frame.time);
        const amount = document.createElement('strong');
        amount.className = 'ifs-peak-amount';
        amount.textContent = peakFrame.amount.toFixed(1) + ' mm/h modelled maximum';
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
        [arrival, peak, probability].filter(Boolean).forEach(node => { node.textContent = 'Unavailable'; });
    });
})();
