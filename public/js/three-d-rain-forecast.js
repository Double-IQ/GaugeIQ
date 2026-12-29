import * as maplibregl from 'https://unpkg.com/maplibre-gl@6.10.0/dist/maplibre-gl.mjs';

(() => {
    const card = document.getElementById('threeDRainForecastCard');
    const mapWrap = document.getElementById('threeDRainForecastMap');
    const mapElement = mapWrap?.querySelector('.three-d-rain-forecast-map-canvas');
    const openButton = document.getElementById('threeDRainForecastOpen');
    const closeButton = document.getElementById('threeDRainForecastClose');
    const status = document.getElementById('threeDRainForecastStatus');
    const timestamp = document.getElementById('threeDRainForecastTimestamp');
    const pitchControl = document.getElementById('threeDRainForecastPitch');
    const pitchValue = document.getElementById('threeDRainForecastPitchValue');
    const rainToggle = document.getElementById('threeDRainForecastRainToggle');
    const playToggle = document.getElementById('threeDRainForecastPlayToggle');
    const resetButton = document.getElementById('threeDRainForecastReset');
    if (!card || !mapWrap || !mapElement || !openButton || !status) return;

    const locationId = String(card.dataset.locationId || document.body?.dataset.locationId || '1');
    const latitude = Number(card.dataset.latitude);
    const longitude = Number(card.dataset.longitude);
    const locationName = String(card.dataset.locationName || 'Selected location');
    const validCenter = Number.isFinite(latitude) && Number.isFinite(longitude);
    const state = {
        map: null, opening: false, loaded: false, frames: [], layers: [],
        activeFrame: 0, animationTimer: null, refreshTimer: null,
        scheduleBusy: false, rainEnabled: true, playing: true,
        bounds: null, lastScheduleKey: ''
    };

    const setStatus = (message, stateName = 'loading') => {
        status.textContent = message;
        status.dataset.state = stateName;
    };

    const formatFrameTime = value => {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return 'TIME UNAVAILABLE';
        return date.toLocaleString('en-ZA', {
            timeZone: 'Africa/Johannesburg', day: '2-digit', month: 'short',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
        }) + ' SAST';
    };

    const tileUrl = (frame, variable) => {
        const params = new URLSearchParams({
            time: frame.time,
            location_id: locationId,
            variable,
            v: String(frame.preparedAt || '')
        });
        return '/api/weather-map-observation-tile.php?' + params.toString() +
            '&z={z}&x={x}&y={y}';
    };

    const readOpacity = () => {
        try {
            const saved = JSON.parse(localStorage.getItem('gaugeiqWeatherMapAppearance') || '{}');
            return {
                cloud: Math.max(0, Math.min(1, Number(saved.cloudOpacity ?? 100) / 100)),
                rain: Math.max(0, Math.min(1, Number(saved.precipitationOpacity ?? 35) / 100))
            };
        } catch (error) {
            return { cloud: 1, rain: 0.35 };
        }
    };

    const clearFrames = () => {
        if (!state.map) return;
        state.layers.forEach(layer => {
            if (state.map.getLayer(layer.id)) state.map.removeLayer(layer.id);
        });
        state.frames.forEach(frame => {
            frame.sourceIds.forEach(id => {
                if (state.map.getSource(id)) state.map.removeSource(id);
            });
        });
        state.frames = [];
        state.layers = [];
        state.activeFrame = 0;
    };

    const setFrameOpacity = (index, immediate = false) => {
        if (!state.map || !state.frames.length) return;
        const opacity = readOpacity();
        state.layers.forEach(layer => {
            const active = layer.frameIndex === index;
            const visible = active && (layer.variable !== 'precipitation' || state.rainEnabled);
            const target = visible
                ? (layer.variable === 'precipitation' ? opacity.rain : opacity.cloud)
                : 0;
            state.map.setPaintProperty(layer.id, 'raster-opacity', target);
            state.map.setPaintProperty(layer.id, 'raster-opacity-transition', {
                duration: immediate ? 0 : 650, delay: 0
            });
        });
        state.activeFrame = index;
        const frame = state.frames[index];
        if (timestamp && frame) timestamp.textContent = 'OBSERVATION · ' + formatFrameTime(frame.time);
    };

    const stopAnimation = () => {
        if (state.animationTimer !== null) {
            window.clearInterval(state.animationTimer);
            state.animationTimer = null;
        }
    };

    const startAnimation = () => {
        stopAnimation();
        if (!state.playing || state.frames.length < 2) return;
        state.animationTimer = window.setInterval(() => {
            const next = (state.activeFrame + 1) % state.frames.length;
            setFrameOpacity(next);
        }, 3000);
    };

    const installFrames = schedule => {
        const incoming = Array.isArray(schedule.frames) ? schedule.frames : [];
        if (!incoming.length || incoming.length > 4) {
            throw new Error('No complete published satellite observation frames are available.');
        }
        const key = incoming.map(frame => frame.time + '|' + frame.preparedAt).join(',');
        if (key === state.lastScheduleKey) return;
        const bounds = incoming[0].regionBounds;
        if (!Array.isArray(bounds) || bounds.length !== 4 || !bounds.every(Number.isFinite)) {
            throw new Error('The published satellite coverage bounds are invalid.');
        }
        const ordered = [...incoming].sort((a, b) => Date.parse(a.time) - Date.parse(b.time));
        const opacity = readOpacity();
        const nextFrames = [];
        const nextLayers = [];
        const token = Date.now().toString(36);
        ordered.forEach((frame, index) => {
            const frameState = { ...frame, sourceIds: [] };
            const variables = ['cloud_cover'];
            if (frame.precipitationAvailable === true) variables.push('precipitation');
            variables.forEach(variable => {
                const sourceId = 'gaugeiq-3d-' + token + '-f' + index + '-' + variable;
                const layerId = sourceId + '-layer';
                state.map.addSource(sourceId, {
                    type: 'raster',
                    tiles: [tileUrl(frame, variable)],
                    bounds,
                    tileSize: 512,
                    minzoom: 2,
                    maxzoom: 2,
                    attribution: variable === 'cloud_cover'
                        ? 'EUMETSAT MTG cloud observations'
                        : 'EUMETSAT satellite-derived precipitation'
                });
                state.map.addLayer({
                    id: layerId,
                    type: 'raster',
                    source: sourceId,
                    paint: {
                        'raster-opacity': 0,
                        'raster-opacity-transition': { duration: 0, delay: 0 },
                        'raster-fade-duration': 0,
                        'raster-resampling': 'linear'
                    }
                });
                frameState.sourceIds.push(sourceId);
                nextLayers.push({ id: layerId, frameIndex: index, variable });
            });
            nextFrames.push(frameState);
        });
        clearFrames();
        state.frames = nextFrames;
        state.layers = nextLayers;
        state.bounds = bounds;
        state.lastScheduleKey = key;
        setFrameOpacity(0, true);
        startAnimation();
        setStatus('LIVE · ' + nextFrames.length + ' PUBLISHED FRAMES', 'ready');
    };

    const refreshFrames = async () => {
        if (state.scheduleBusy || !state.map || document.visibilityState !== 'visible') return;
        state.scheduleBusy = true;
        try {
            const response = await fetch('/api/weather-map-frames.php?location_id=' +
                encodeURIComponent(locationId), { cache: 'no-store' });
            if (!response.ok) throw new Error('Satellite observations are temporarily unavailable (HTTP ' + response.status + ').');
            const schedule = await response.json();
            installFrames(schedule);
        } catch (error) {
            setStatus(error?.message || 'Could not load published satellite observations.', 'error');
        } finally {
            state.scheduleBusy = false;
        }
    };

    const createMap = async () => {
        if (state.map || state.opening) return;
        state.opening = true;
        setStatus('LOADING 3D TERRAIN…', 'loading');
        try {
            const map = new maplibregl.Map({
                container: mapElement,
                style: { version: 8, sources: {}, layers: [] },
                center: validCenter ? [longitude, latitude] : [0, 0],
                zoom: 2,
                minZoom: 2,
                maxZoom: 8,
                pitch: 58,
                bearing: -18,
                maxPitch: 78,
                attributionControl: false,
                cooperativeGestures: true,
                canvasContextAttributes: { antialias: true }
            });
            state.map = map;
            map.addControl(new maplibregl.NavigationControl({ visualizePitch: true }), 'top-right');
            map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-right');
            map.on('error', event => {
                const message = event?.error?.message || 'A map resource failed to load.';
                if (message.toLowerCase().includes('elevation') || message.toLowerCase().includes('terrain')) {
                    setStatus('3D terrain source unavailable; satellite map remains available.', 'warning');
                }
            });
            map.on('load', async () => {
                try {
                    map.addSource('gaugeiq-3d-terrain-dem', {
                        type: 'raster-dem',
                        tiles: ['https://s3.amazonaws.com/elevation-tiles-prod/terrarium/{z}/{x}/{y}.png'],
                        tileSize: 256,
                        maxzoom: 15,
                        encoding: 'terrarium',
                        attribution: 'Terrain elevation: Mapzen / AWS Open Data'
                    });
                    map.setTerrain({ source: 'gaugeiq-3d-terrain-dem', exaggeration: 1.25 });
                    map.addSource('gaugeiq-3d-copernicus-satellite', {
                        type: 'raster',
                        tiles: ['https://tiles.maps.eox.at/wms?FORMAT=image%2Fjpeg&TRANSPARENT=FALSE&VERSION=1.1.1&SERVICE=WMS&REQUEST=GetMap&LAYERS=s2cloudless_3857&STYLES=&SRS=EPSG%3A3857&WIDTH=512&HEIGHT=512&BBOX={bbox-epsg-3857}'],
                        tileSize: 512,
                        maxzoom: 13,
                        attribution: 'EOxCloudless (Contains modified Copernicus Sentinel data 2016 & 2017)'
                    });
                    map.addLayer({
                        id: 'gaugeiq-3d-copernicus-satellite-layer',
                        type: 'raster',
                        source: 'gaugeiq-3d-copernicus-satellite',
                        paint: { 'raster-opacity': 1, 'raster-fade-duration': 150 }
                    });
                    if (validCenter) {
                        map.addSource('gaugeiq-3d-selected-location', {
                            type: 'geojson',
                            data: {
                                type: 'Feature',
                                geometry: { type: 'Point', coordinates: [longitude, latitude] },
                                properties: { name: locationName }
                            }
                        });
                        map.addLayer({
                            id: 'gaugeiq-3d-selected-location-dot',
                            type: 'circle',
                            source: 'gaugeiq-3d-selected-location',
                            paint: {
                                'circle-radius': 5,
                                'circle-color': '#ffffff',
                                'circle-stroke-color': '#087da8',
                                'circle-stroke-width': 2
                            }
                        });
                    }
                    await refreshFrames();
                    state.loaded = true;
                } catch (error) {
                    setStatus(error?.message || 'The 3D map could not be initialized.', 'error');
                }
            });
            map.on('pitchend', () => {
                if (pitchControl) {
                    pitchControl.value = String(Math.round(map.getPitch()));
                    pitchValue.textContent = Math.round(map.getPitch()) + '°';
                }
            });
            state.refreshTimer = window.setInterval(refreshFrames, 60000);
        } catch (error) {
            setStatus(error?.message || 'Could not start the 3D map.', 'error');
        } finally {
            state.opening = false;
        }
    };

    const openView = async () => {
        mapWrap.hidden = false;
        card.classList.add('is-expanded');
        openButton.setAttribute('aria-expanded', 'true');
        openButton.textContent = '3D VIEW OPEN';
        await createMap();
        if (state.map) window.requestAnimationFrame(() => state.map.resize());
    };
    const closeView = () => {
        mapWrap.hidden = true;
        card.classList.remove('is-expanded');
        openButton.setAttribute('aria-expanded', 'false');
        openButton.textContent = 'OPEN 3D VIEW';
        if (state.map) state.map.resize();
    };

    openButton.addEventListener('click', () => {
        if (mapElement.hidden) openView();
        else closeView();
    });
    if (closeButton) closeButton.addEventListener('click', closeView);
    if (pitchControl) pitchControl.addEventListener('input', () => {
        const value = Number(pitchControl.value);
        pitchValue.textContent = value + '°';
        if (state.map) state.map.easeTo({ pitch: value, duration: 120 });
    });
    if (rainToggle) rainToggle.addEventListener('click', () => {
        state.rainEnabled = !state.rainEnabled;
        rainToggle.setAttribute('aria-pressed', String(state.rainEnabled));
        rainToggle.textContent = state.rainEnabled ? 'RAIN · ON' : 'RAIN · OFF';
        setFrameOpacity(state.activeFrame, true);
    });
    if (playToggle) playToggle.addEventListener('click', () => {
        state.playing = !state.playing;
        playToggle.setAttribute('aria-pressed', String(state.playing));
        playToggle.textContent = state.playing ? 'PAUSE' : 'PLAY';
        if (state.playing) startAnimation();
        else stopAnimation();
    });
    if (resetButton) resetButton.addEventListener('click', () => {
        if (state.map && validCenter) state.map.flyTo({
            center: [longitude, latitude], zoom: 2, pitch: 58, bearing: -18, duration: 900
        });
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && !mapWrap.hidden) refreshFrames();
    });
})();
