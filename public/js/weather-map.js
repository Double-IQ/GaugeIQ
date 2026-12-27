import * as maplibregl from 'https://unpkg.com/maplibre-gl@6.10.0/dist/maplibre-gl.mjs';

const OMWeatherMapLayer = await import('https://unpkg.com/@openmeteo/weather-map-layer@0.3.1/dist/index.mjs');

const appearanceDefaults = {
            mapStyle: 'dark',
            mapProjection: 'mercator',
            interpolation: 'cubic',
            precipitationOpacity: 35,
            cloudOpacity: 100,
            precipitationColors: ['#00E5FF', '#A6FF00', '#FF8C00', '#FFD000', '#FF3030'],
            precipitationColorOpacities: [100, 100, 100, 100, 100],
            cloudColors: ['#e2e8f0', '#cbd5e1', '#94a3b8', '#475569'],
            weatherRegionBounds: null
        };
        let appearance = { ...appearanceDefaults };
        const activeLocationId = String(document.body?.dataset.locationId || '1');
        try {
            const savedAppearance = JSON.parse(localStorage.getItem('gaugeiqWeatherMapAppearance') || 'null');
            if (savedAppearance && typeof savedAppearance === 'object') {
                appearance = { ...appearanceDefaults, ...savedAppearance };
                const locationBounds = savedAppearance.weatherRegionBoundsByLocation?.[activeLocationId];
                if (Array.isArray(locationBounds) && locationBounds.length === 4 && locationBounds.every(Number.isFinite)) {
                    appearance.weatherRegionBounds = locationBounds;
                } else if (activeLocationId !== '1') {
                    // Legacy single-location bounds belong to Location 1 only.
                    // Let each other location start with a rectangle around its own coordinates.
                    appearance.weatherRegionBounds = null;
                }
            }
        } catch (error) {
            console.warn('Could not read saved weather-map appearance settings.', error);
        }

        // Apply the requested 65% precipitation transparency (35% opacity) once
        // to existing saved browser preferences. Later user-selected changes remain intact.
        if (Number(appearance.weatherMapPrecipitationOpacityFixVersion || 0) < 2) {
            appearance.precipitationOpacity = 35;
            appearance.weatherMapPrecipitationOpacityFixVersion = 2;
            try {
                localStorage.setItem('gaugeiqWeatherMapAppearance', JSON.stringify(appearance));
            } catch (error) {
                console.warn('Could not save the precipitation-opacity migration.', error);
            }
        }

        // Regional weather coverage must always use a flat Mercator map.
        // Older saved preferences may still contain the Globe projection.
        appearance.mapProjection = 'mercator';
        if (Number(appearance.weatherMapCoverageFixVersion || 0) < 3) {
            appearance.weatherMapCoverageFixVersion = 3;
            try {
                localStorage.setItem('gaugeiqWeatherMapAppearance', JSON.stringify(appearance));
            } catch (error) {
                console.warn('Could not save weather-map appearance migration.', error);
            }
        }

        // The map can be restored from the browser back/forward cache after
        // changing Appearance. Re-read saved settings on restoration so the
        // protocol's colour scale (including per-colour cloud alpha) is rebuilt.
        const supportedInterpolations = ['nearest', 'linear', 'cubic', 'monotone'];
        if (!supportedInterpolations.includes(appearance.interpolation)) appearance.interpolation = 'cubic';
        const initialAppearanceSnapshot = JSON.stringify(appearance);
        window.addEventListener('pageshow', event => {
            if (!event.persisted) return;
            try {
                const saved = JSON.parse(localStorage.getItem('gaugeiqWeatherMapAppearance') || 'null');
                const restoredAppearance = saved && typeof saved === 'object'
                    ? { ...appearanceDefaults, ...saved }
                    : { ...appearanceDefaults };
                if (JSON.stringify(restoredAppearance) !== initialAppearanceSnapshot) {
                    window.location.reload();
                }
            } catch (error) {
                console.warn('Could not refresh weather-map appearance after returning from settings.', error);
            }
        });

        // Keep the palette's RGB channels untouched. Per-colour opacity is
        // represented exclusively by the fourth (alpha) channel.
        function hexToRgba(hex, opacityPercent = 100) {
            const value = /^#[0-9a-f]{6}$/i.test(hex) ? hex.slice(1) : '000000';
            const opacity = Math.max(0, Math.min(100, Number(opacityPercent)));
            return [
                parseInt(value.slice(0, 2), 16),
                parseInt(value.slice(2, 4), 16),
                parseInt(value.slice(4, 6), 16),
                (Number.isFinite(opacity) ? opacity : 100) / 100
            ];
        }

        
const { BrowserBlockCache } = await import('https://unpkg.com/@openmeteo/file-reader@0.0.21/dist/esm/index.browser.js');

const persistentMapCache = new BrowserBlockCache({
    cacheName: 'om-gaugeiq-weather-map-blocks-v2',
    blockSize: 64 * 1024,
    maxBytes: 192 * 1024 * 1024,
    evictionFraction: 0.15
});

// Proxy Open-Meteo .om traffic through GaugeIQ while preserving the HTTP
// contract expected by OmHttpBackend: HEAD metadata with Content-Length,
// followed by byte-range GET requests.
const gaugeIqOriginalFetch = window.fetch.bind(window);
let animationNetworkProgress = null;

function trackWeatherProxyRequest(proxyUrl, sendRequest) {
    const progress = animationNetworkProgress;
    if (!progress) return sendRequest();
    const isMetadata = proxyUrl.searchParams.get('metadata') === '1';
    progress.started++;
    if (isMetadata) progress.metadataStarted++;
    else progress.rangeStarted++;
    progress.active++;
    progress.onUpdate?.();
    const startedAt = performance.now();
    return sendRequest().then(response => {
        progress.active = Math.max(0, progress.active - 1);
        progress.completed++;
        if (isMetadata) progress.metadataCompleted++;
        else {
            progress.rangeCompleted++;
            const contentRange = response.headers.get('Content-Range') || '';
            const rangeMatch = contentRange.match(/bytes\s+(\d+)-(\d+)\/\d+/i);
            const contentLength = Number(response.headers.get('Content-Length') || 0);
            progress.bytes += rangeMatch ? Number(rangeMatch[2]) - Number(rangeMatch[1]) + 1 : (Number.isFinite(contentLength) ? contentLength : 0);
        }
        progress.lastRequestMs = Math.round(performance.now() - startedAt);
        progress.onUpdate?.();
        return response;
    }, error => {
        progress.active = Math.max(0, progress.active - 1);
        progress.failed++;
        progress.lastError = error?.message || 'Network request failed';
        progress.onUpdate?.();
        throw error;
    });
}

window.fetch = (input, init) => {
    let request;
    try {
        request = input instanceof Request ? new Request(input, init) : new Request(input, init);
    } catch (error) {
        return gaugeIqOriginalFetch(input, init);
    }

    let parsedUrl;
    try {
        parsedUrl = new URL(request.url, window.location.href);
    } catch (error) {
        return gaugeIqOriginalFetch(input, init);
    }

    if (parsedUrl.protocol !== 'https:' ||
        parsedUrl.hostname !== 'openmeteo.s3.amazonaws.com' ||
        !parsedUrl.pathname.startsWith('/data_spatial/ecmwf_ifs025/') ||
        !parsedUrl.pathname.endsWith('.om')) {
        return gaugeIqOriginalFetch(input, init);
    }

    const proxyUrl = new URL('/api/weather-map-proxy.php', window.location.origin);
    proxyUrl.searchParams.set('url', parsedUrl.href);

    // OmHttpBackend determines the file size exclusively from a HEAD
    // response's Content-Length. Use a same-origin JSON metadata request and
    // synthesize that HEAD response, avoiding hosting-stack HEAD header quirks.
    if (request.method === 'HEAD') {
        proxyUrl.searchParams.set('metadata', '1');
        return trackWeatherProxyRequest(proxyUrl, () => gaugeIqOriginalFetch(proxyUrl.href, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            signal: request.signal
        })).then(async response => {
            if (!response.ok) return response;
            const metadata = await response.json();
            if (animationNetworkProgress) {
                animationNetworkProgress.sourceFileSize = Number(metadata.size) || 0;
                animationNetworkProgress.onUpdate?.();
            }
            if (!Number.isSafeInteger(Number(metadata.size)) || Number(metadata.size) <= 0) {
                throw new Error('Weather-map proxy returned invalid file-size metadata.');
            }
            const headers = new Headers({
                'Content-Length': String(metadata.size),
                'Accept-Ranges': 'bytes'
            });
            if (metadata.etag) headers.set('ETag', metadata.etag);
            if (metadata.last_modified) headers.set('Last-Modified', metadata.last_modified);
            return new Response(null, { status: 200, headers });
        });
    }

    return trackWeatherProxyRequest(proxyUrl, () => gaugeIqOriginalFetch(new Request(proxyUrl.href, request)));
};

const protocolOptions = OMWeatherMapLayer.defaultOmProtocolSettings;
protocolOptions.fileReaderConfig = {
    ...protocolOptions.fileReaderConfig,
    cache: persistentMapCache
};
        const precipitationColors = appearance.precipitationColors.length >= 5
            ? appearance.precipitationColors.slice(0, 5)
            : [...appearance.precipitationColors, ...appearanceDefaults.precipitationColors.slice(appearance.precipitationColors.length)];
        const precipitationColorOpacities = Array.isArray(appearance.precipitationColorOpacities)
            ? [...appearance.precipitationColorOpacities, ...[100, 100, 100, 100, 100].slice(appearance.precipitationColorOpacities.length)].slice(0, 5)
            : [100, 100, 100, 100, 100];
        protocolOptions.colorScales = {
            ...protocolOptions.colorScales,
            precipitation: {
                type: 'breakpoint',
                unit: 'mm/h',
                breakpoints: [0, 1, 1.1, 2, 2.1, 5, 5.1, 10],
                colors: [
                    [0, 0, 0, 0],
                    hexToRgba(precipitationColors[0], precipitationColorOpacities[0]),
                    hexToRgba(precipitationColors[1], precipitationColorOpacities[1]),
                    hexToRgba(precipitationColors[1], precipitationColorOpacities[1]),
                    hexToRgba(precipitationColors[2], precipitationColorOpacities[2]),
                    hexToRgba(precipitationColors[2], precipitationColorOpacities[2]),
                    hexToRgba(precipitationColors[3], precipitationColorOpacities[3]),
                    hexToRgba(precipitationColors[4], precipitationColorOpacities[4])
                ]
            },
            cloud_cover: {
                type: 'breakpoint',
                unit: '%',
                breakpoints: [0, 25, 50, 75, 100],
                colors: [
                    [0, 0, 0, 0],
                    ...appearance.cloudColors.map((color, index) => hexToRgba(color, appearance.cloudColorOpacities?.[index] ?? 100))
                ]
            }
        };


        const mapElement = document.getElementById('map');
        const status = document.getElementById('map-status');
        const serverStatus = document.getElementById('map-server-status');
        const animationToggle = document.getElementById('map-animation-toggle') || { disabled: true, textContent: '', setAttribute() {}, addEventListener() {} };
        const frameTimeLabel = document.getElementById('map-frame-time');
        const feedDelayLabel = document.getElementById('weatherMapFeedDelay');

        const displayedFrameLabel = document.getElementById('weatherMapDisplayedFrame');
        const frameProgressBar = document.getElementById('map-frame-progress');
        const config = {
            latitude: Number(mapElement?.dataset.latitude),
            longitude: Number(mapElement?.dataset.longitude)
        };
        if (!mapElement || !Number.isFinite(config.latitude) || !Number.isFinite(config.longitude)) {
            if (status) status.textContent = 'Map unavailable: location coordinates are missing.';
            throw new Error('GaugeIQ weather map configuration is missing or invalid.');
        }

        // Reuse the bottom-left Tiles counter position for the three feed-health dots.
        const feedStatusDots = document.getElementById('weatherMapPrefetchTiles');
        if (feedStatusDots) {
            feedStatusDots.classList.add('gaugeiq-map-feed-dots');
            feedStatusDots.setAttribute('role', 'group');
            feedStatusDots.setAttribute('aria-label', 'Cloud, rain and lightning feed status');
            [
                ['cloud', 'Cloud feed'],
                ['rain', 'Rain feed'],
                ['lightning', 'Lightning feed']
            ].forEach(([feed, label]) => {
                const dot = document.createElement('span');
                dot.className = 'gaugeiq-map-feed-dot is-checking';
                dot.dataset.feed = feed;
                dot.setAttribute('role', 'img');
                dot.setAttribute('aria-label', label + ': checking');
                dot.title = label + ': checking';
                feedStatusDots.appendChild(dot);
            });
        }

        function updateMapFeedDot(feed, state, detail = '') {
            const dot = feedStatusDots.querySelector('[data-feed="' + feed + '"]');
            if (!dot) return;
            const normalized = state === 'online' ? 'online'
                : state === 'delay' || state === 'delayed' ? 'delay'
                : state === 'checking' ? 'checking' : 'offline';
            const label = feed === 'cloud' ? 'Cloud' : feed === 'rain' ? 'Rain' : 'Lightning';
            dot.classList.remove('is-checking', 'is-online', 'is-delay', 'is-offline');
            dot.classList.add('is-' + normalized);
            const statusLabel = normalized === 'online' ? 'online'
                : normalized === 'delay' ? 'delayed'
                : normalized === 'offline' ? 'offline' : 'checking';
            dot.setAttribute('aria-label', label + ' feed: ' + statusLabel);
            dot.title = detail || (label + ' feed: ' + statusLabel);
        }

        const defaultRegionHalfLatitude = 2.25;
        const defaultRegionHalfLongitude = Math.min(
            25,
            defaultRegionHalfLatitude / Math.max(0.15, Math.cos(config.latitude * Math.PI / 180))
        );
        const defaultRegionBounds = [
            Math.max(-180, config.longitude - defaultRegionHalfLongitude),
            Math.max(-85, config.latitude - defaultRegionHalfLatitude),
            Math.min(180, config.longitude + defaultRegionHalfLongitude),
            Math.min(85, config.latitude + defaultRegionHalfLatitude)
        ];
        const savedRegionBounds = appearance.weatherRegionBounds;
        const validRegionBounds = Array.isArray(savedRegionBounds) && savedRegionBounds.length === 4 &&
            savedRegionBounds.every(Number.isFinite) && savedRegionBounds[0] >= -180 &&
            savedRegionBounds[2] <= 180 && savedRegionBounds[1] >= -85 &&
            savedRegionBounds[3] <= 85 && savedRegionBounds[0] < savedRegionBounds[2] &&
            savedRegionBounds[1] < savedRegionBounds[3];
        let weatherRegionBounds = validRegionBounds ? [...savedRegionBounds] : [...defaultRegionBounds];
        const weatherRegionClip = { geojson: null, bounds: weatherRegionBounds };
        const makeWeatherRegionFeature = bounds => ({
            type: 'Feature',
            properties: {},
            geometry: {
                type: 'Polygon',
                coordinates: [[
                    [bounds[0], bounds[1]],
                    [bounds[2], bounds[1]],
                    [bounds[2], bounds[3]],
                    [bounds[0], bounds[3]],
                    [bounds[0], bounds[1]]
                ]]
            }
        });
        const applyWeatherRegionBounds = bounds => {
            weatherRegionBounds = [...bounds];
            weatherRegionClip.geojson = makeWeatherRegionFeature(weatherRegionBounds);
            weatherRegionClip.bounds = weatherRegionBounds;
            protocolOptions.clippingOptions = {
                geojson: weatherRegionClip.geojson,
                bounds: weatherRegionClip.bounds
            };
        };
        applyWeatherRegionBounds(weatherRegionBounds);
        maplibregl.addProtocol('om', (params, abortController) =>
            OMWeatherMapLayer.omProtocol(params, abortController, protocolOptions)
        );

        // GaugeIQ's regional weather map is intentionally fixed at zoom level 2.
        // Migrate any previously saved zoom-4 preference back to zoom 2 once.
        let savedMapZoom = 2;
        try {
            const zoomMigrationVersion = Number(localStorage.getItem('gaugeiqWeatherMapZoomFixVersion') || 0);
            const storedZoom = Number(localStorage.getItem('gaugeiqWeatherMapZoom'));
            if (zoomMigrationVersion < 2) {
                localStorage.setItem('gaugeiqWeatherMapZoom', '2');
                localStorage.setItem('gaugeiqWeatherMapZoomFixVersion', '2');
            } else if (Number.isFinite(storedZoom)) {
                savedMapZoom = 2;
            }
        } catch (error) {
            console.warn('Could not restore the weather-map zoom preference.', error);
        }

        let mapInstance = null;
        function createMap() {
        if (mapInstance) { mapInstance.resize(); return; }
        const map = new maplibregl.Map({
            container: 'map',
            style: {
                version: 8,
                sources: {},
                layers: []
            },
            // Use the 512 px map tile grid. Weather observation overlays
            // remain independent raster sources with their own native tile size.
            center: [config.longitude, config.latitude],
            projection: { name: 'mercator' },
            zoom: savedMapZoom,
            minZoom: 2,
            maxZoom: 2,
            maxBounds: [
                [weatherRegionBounds[0], weatherRegionBounds[1]],
                [weatherRegionBounds[2], weatherRegionBounds[3]]
            ],
            cooperativeGestures: false,
            attributionControl: false
        });
        // Keep the regional map fixed at zoom level 2. Disable map zoom gestures
        // and omit the +/- navigation control; normal page scrolling remains usable.
        map.dragPan.disable();
        map.scrollZoom.disable();
        map.boxZoom.disable();
        map.doubleClickZoom.disable();
        map.touchZoomRotate.disable();
        map.keyboard.disable();
        let satelliteBasemapBounds = null;
        const installSatelliteBasemap = bounds => {
            const nextBounds = bounds.map(Number);
            if (satelliteBasemapBounds && nextBounds.every((value, index) =>
                Math.abs(value - satelliteBasemapBounds[index]) < 0.000001
            )) return;

            const sourceId = 'gaugeiq-satellite-basemap-2016';
            if (map.getLayer(sourceId)) map.removeLayer(sourceId);
            if (map.getSource(sourceId)) map.removeSource(sourceId);
            map.addSource('gaugeiq-satellite-basemap-2016', {
                type: 'raster',
                // Request the same 2016 Sentinel-2 Cloudless mosaic through WMS.
                // MapLibre supplies each 512-grid tile's exact EPSG:3857 BBOX;
                // WIDTH/HEIGHT change pixel density, not geographic coverage.
                tiles: ['https://tiles.maps.eox.at/wms?FORMAT=image%2Fjpeg&TRANSPARENT=FALSE&VERSION=1.1.1&SERVICE=WMS&REQUEST=GetMap&LAYERS=s2cloudless_3857&STYLES=&SRS=EPSG%3A3857&WIDTH=512&HEIGHT=512&BBOX={bbox-epsg-3857}'],
                bounds: nextBounds,
                tileSize: 512,
                maxzoom: 13,
                attribution: 'EOxCloudless https://cloudless.eox.at by EOX IT Services GmbH (Contains modified Copernicus Sentinel data 2016 & 2017)'
            });
            const firstExistingLayer = map.getStyle()?.layers?.find(layer => layer.id !== sourceId)?.id;
            map.addLayer({
                id: sourceId,
                type: 'raster',
                source: sourceId,
                paint: { 'raster-opacity': 1, 'raster-fade-duration': 250 }
            }, firstExistingLayer);
            satelliteBasemapBounds = nextBounds;
        };

        const mapCanvas = map.getCanvas();
        mapCanvas.style.touchAction = 'pan-y';
        // Show a live metric scale so coverage can be specified in kilometres.
        const locationMarker = document.createElement('div');
        locationMarker.className = 'gaugeiq-map-location-marker';
        locationMarker.setAttribute('aria-hidden', 'true');
        const locationDot = document.createElement('span');
        locationDot.className = 'gaugeiq-map-location-dot';
        locationMarker.appendChild(locationDot);
        const locationLabel = document.createElement('span');
        locationLabel.className = 'gaugeiq-map-location-label';
        locationLabel.textContent = String(mapElement.dataset.locationName || '').trim();
        if (locationLabel.textContent) locationMarker.appendChild(locationLabel);
        new maplibregl.Marker({ element: locationMarker, anchor: 'left', offset: [-4, 0] })
            .setLngLat([config.longitude, config.latitude])
            .addTo(map);

        let weatherLayerToken = 0;
        let activeSources = [];
        let activeLayers = [];
        let activeLayerOpacities = [];
        let activeLayerVariables = [];
        let animationSources = [];
        let animationLayers = [];
        let animationFrames = [];
        let animationSequence = [];
        // Keep the frame transition proportional to its playback interval.
        const ANIMATION_FRAME_INTERVAL_MS = 3000;
        const ANIMATION_CROSSFADE_RATIO = 0.3;
        const ANIMATION_CROSSFADE_MS = Math.round(ANIMATION_FRAME_INTERVAL_MS * ANIMATION_CROSSFADE_RATIO);
        let animationTimer = null;
        let animationPausedForMapInteraction = false;
        let animationToken = 0;
        let animationPreparing = false;
        let animationCurrentFrame = 0;
        let animationLoadTimeout = null;
        let animationLoadPoll = null;
        let animationLoadError = null;
        let animationFrameSourceAdder = null;
        let latestObservationTimestamp = 0;
        let mapTileState = 'checking';
        let observationFreshnessTimer = null;

        // MTG-LI detections are an independent overlay and health channel.
        const lightningToggle = document.getElementById('weatherMapLightningToggle');
        const lightningHealth = document.getElementById('weatherMapLightningHealth');
        const precipitationToggle = document.getElementById('weatherMapPrecipitationToggle');
        const precipitationStorageKey = 'gaugeiqPrecipitationLayerEnabled';
        let precipitationEnabled = true;
        try { precipitationEnabled = localStorage.getItem(precipitationStorageKey) !== '0'; } catch (error) {}
        const lightningStorageKey = 'gaugeiqLightningLayerEnabled';
        let lightningEnabled = true;
        try { lightningEnabled = localStorage.getItem(lightningStorageKey) !== '0'; } catch (error) {}
        let lightningSourceReady = false;
        let lightningDetections = [];
        let lightningRefreshInProgress = false;
        let lightningRefreshStartedAt = 0;
        let lightningRequestController = null;
        let lightningRequestTimeout = null;
        let lightningRequestToken = 0;
        let lightningRefreshTimer = null;
        let mapStyleReady = false;

        function updateLightningHealth(state, detail = '') {
            updateMapFeedDot('lightning', state, detail || ('Observed lightning feed ' + state));
            if (!lightningHealth) return;
            lightningHealth.classList.remove('is-checking', 'is-online', 'is-delay', 'is-offline');
            lightningHealth.classList.add('is-' + state);
            lightningHealth.textContent = state === 'online' ? 'FEED · ONLINE'
                : state === 'delay' ? 'FEED · DELAY'
                : state === 'offline' ? 'FEED · OFFLINE' : 'FEED · CHECKING';
            lightningHealth.title = detail || ('Observed lightning feed ' + state);
        }

        function applyLightningVisibility() {
            if (!lightningSourceReady) return;
            ['gaugeiq-lightning-glow', 'gaugeiq-lightning-clusters', 'gaugeiq-lightning-points'].forEach(id => {
                if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', lightningEnabled ? 'visible' : 'none');
            });
        }

        function updateLightningToggle() {
            if (lightningToggle) {
                lightningToggle.setAttribute('aria-pressed', lightningEnabled ? 'true' : 'false');
                lightningToggle.setAttribute('aria-label', (lightningEnabled ? 'Hide' : 'Show') + ' observed lightning detections');

            }

            // Lightning is an independent observed feed. Initialise it as soon as
            // the base map style is ready; a delayed satellite animation must not
            // leave the lightning layer stuck on CHECKING.
            if (mapStyleReady) {
                // Feed health is independent of whether the user displays the
                // lightning overlay. Keep the hidden source refreshed so the
                // status badge never remains on CHECKING while the layer is OFF.
                // Resolve feed health independently of vector-layer creation.
                // A rendering problem must never leave the feed badge on CHECKING.
                refreshLightningData();
                if (!lightningSourceReady) addLightningLayers();
                else applyLightningVisibility();
                // Satellite raster layers may have been added after the lightning
                // source. Re-raise the vector overlay whenever the user enables it.
                ensureLightningTopmost();
                if (lightningRefreshTimer === null) {
                    lightningRefreshTimer = window.setInterval(refreshLightningData, 30 * 60 * 1000);
                }
            } else {
                applyLightningVisibility();
            }
        }

        function lightningFeatureCollection(detections) {
            const now = Date.now();
            const features = detections.flatMap(item => {
                const timestamp = Date.parse(String(item.time || ''));
                const latitude = Number(item.latitude);
                const longitude = Number(item.longitude);
                if (!Number.isFinite(timestamp) || !Number.isFinite(latitude) || !Number.isFinite(longitude)) return [];
                const age = Math.max(0, now - timestamp);
                if (age > 60 * 60 * 1000 || timestamp > now + 60 * 1000) return [];
                const ageMinutes = age / 60000;
                const ageBucket = ageMinutes <= 5 ? '0-5'
                    : ageMinutes <= 10 ? '5-10'
                    : ageMinutes <= 20 ? '10-20'
                    : ageMinutes <= 30 ? '20-30'
                    : ageMinutes <= 45 ? '30-45' : '45-60';
                return [{
                    type: 'Feature',
                    id: String(item.id || (timestamp + ':' + latitude + ':' + longitude)),
                    properties: {
                        time: String(item.time),
                        age_bucket: ageBucket,
                        age_minutes: ageMinutes,
                        radiance: Number(item.radiance || 0)
                    },
                    geometry: { type: 'Point', coordinates: [longitude, latitude] }
                }];
            });
            return { type: 'FeatureCollection', features };
        }

        function ensureLightningTopmost() {
            if (!lightningEnabled || !lightningSourceReady) return;
            ['gaugeiq-lightning-glow', 'gaugeiq-lightning-clusters', 'gaugeiq-lightning-points'].forEach(id => {
                if (map.getLayer(id)) map.moveLayer(id);
            });
        }

        function showLightningDetail(feature) {
            const coordinates = feature.geometry.coordinates.slice();
            const stamp = new Date(feature.properties.time);
            const popup = document.createElement('div');
            const heading = document.createElement('strong');
            heading.textContent = 'OBSERVED LIGHTNING';
            const time = document.createElement('div');
            time.textContent = stamp.toLocaleString('en-ZA', {
                timeZone: 'Africa/Johannesburg',
                day: '2-digit', month: 'short', year: 'numeric',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
            }) + ' SAST';
            const position = document.createElement('div');
            position.textContent = coordinates[1].toFixed(4) + '°, ' + coordinates[0].toFixed(4) + '°';
            popup.append(heading, time, position);
            new maplibregl.Popup({ closeButton: true, closeOnClick: true, maxWidth: '240px' })
                .setLngLat(coordinates).setDOMContent(popup).addTo(map);
        }

        function addLightningLayers() {
            const iconCanvas = document.createElement('canvas');
            iconCanvas.width = 32;
            iconCanvas.height = 32;
            const context = iconCanvas.getContext('2d');
            context.fillStyle = '#ffffff';
            context.beginPath();
            context.moveTo(18, 1);
            context.lineTo(7, 18);
            context.lineTo(14, 18);
            context.lineTo(11, 31);
            context.lineTo(26, 12);
            context.lineTo(18, 12);
            context.closePath();
            context.fill();
            // Pass explicit pixel data to MapLibre. Its canvas-image overload can
            // misread the backing dimensions on some mobile/browser combinations.
            map.addImage('gaugeiq-lightning-bolt',
                context.getImageData(0, 0, iconCanvas.width, iconCanvas.height), { sdf: true });

            map.addSource('gaugeiq-lightning-source', {
                type: 'geojson',
                data: lightningFeatureCollection(lightningDetections),
                cluster: true,
                clusterRadius: 8,
                clusterMaxZoom: 4,
                clusterProperties: {
                    youngest_age_minutes: ['min', ['get', 'age_minutes']]
                }
            });
            // Lightning density uses overlapping, fixed-footprint circles.
            // Strike count changes colour and glow only; it never changes radius.
            // The soft pink underlay creates the halo around the brightest cores.
            map.addLayer({
                id: 'gaugeiq-lightning-glow',
                type: 'circle',
                source: 'gaugeiq-lightning-source',
                filter: ['has', 'point_count'],
                paint: {
                    'circle-color': '#FF55C8',
                    'circle-radius': 8.5,
                    'circle-opacity': ['*',
                        ['step', ['get', 'point_count'], 0.12, 5, 0.2, 15, 0.32, 40, 0.48, 100, 0.68, 250, 0.82],
                        ['interpolate', ['linear'],
                            ['/', ['get', 'youngest_age_minutes'], ['max', 1, ['get', 'point_count']]],
                            0, 1,
                            60, 0.04
                        ]
                    ],
                    'circle-blur': 0.9
                }
            });
            map.addLayer({
                id: 'gaugeiq-lightning-clusters',
                type: 'circle',
                source: 'gaugeiq-lightning-source',
                filter: ['has', 'point_count'],
                paint: {
                    'circle-color': ['step', ['get', 'point_count'],
                        '#7020A8',
                        5, '#A52AAB',
                        15, '#D52B9D',
                        40, '#FF55C8',
                        100, '#FF9BE8',
                        250, '#FFFFFF'
                    ],
                    'circle-radius': 4.5,
                    'circle-opacity': ['*', 0.9,
                        ['interpolate', ['linear'],
                            ['/', ['get', 'youngest_age_minutes'], ['max', 1, ['get', 'point_count']]],
                            0, 1,
                            60, 0.04
                        ]
                    ],
                    'circle-stroke-opacity': ['interpolate', ['linear'],
                        ['/', ['get', 'youngest_age_minutes'], ['max', 1, ['get', 'point_count']]],
                        0, 1,
                        60, 0.04
                    ],
                    'circle-stroke-color': ['step', ['get', 'point_count'],
                        '#A52AAB',
                        40, '#FF55C8',
                        100, '#FF9BE8',
                        250, '#FFFFFF'
                    ],
                    'circle-stroke-width': 0.5,
                    'circle-blur': 0.18
                }
            });
            map.addLayer({
                id: 'gaugeiq-lightning-points',
                type: 'symbol',
                source: 'gaugeiq-lightning-source',
                filter: ['!', ['has', 'point_count']],
                layout: {
                    'icon-image': 'gaugeiq-lightning-bolt',
                    'icon-size': 0.34,
                    'icon-allow-overlap': true,
                    'icon-ignore-placement': true,
                    'icon-rotation-alignment': 'viewport',
                    'icon-pitch-alignment': 'viewport'
                },
                paint: {
                    'icon-color': ['match', ['get', 'age_bucket'],
                        '0-5', '#FF38B8',
                        '5-10', '#E000FF',
                        '10-20', '#A020F0',
                        '#7952A8'
                    ],
                    'icon-halo-color': ['match', ['get', 'age_bucket'],
                        '0-5', '#FF38B8',
                        '5-10', '#E000FF',
                        '10-20', '#A020F0',
                        '#7952A8'
                    ],
                    'icon-opacity': ['interpolate', ['linear'], ['get', 'age_minutes'], 0, 1, 60, 0.04],
                    'icon-halo-opacity': ['interpolate', ['linear'], ['get', 'age_minutes'], 0, 1, 60, 0.04],
                    'icon-halo-width': 1.4,
                    'icon-halo-blur': 1.2
                }
            });
            map.on('click', 'gaugeiq-lightning-clusters', event => {
                const feature = event.features?.[0];
                if (!feature) return;
                const coordinates = feature.geometry.coordinates.slice();
                const source = map.getSource('gaugeiq-lightning-source');
                const popup = document.createElement('div');
                const heading = document.createElement('strong');
                heading.textContent = Number(feature.properties.point_count || 0).toLocaleString('en-ZA') + ' OBSERVED FLASHES';
                const detail = document.createElement('div');
                detail.textContent = 'Select a detection to inspect its time and position.';
                popup.append(heading, detail);
                const clusterPopup = new maplibregl.Popup({ closeButton: true, closeOnClick: true, maxWidth: '260px' })
                    .setLngLat(coordinates).setDOMContent(popup).addTo(map);
                source.getClusterLeaves(Number(feature.properties.cluster_id), 20, 0, (error, leaves) => {
                    if (error || !Array.isArray(leaves)) {
                        detail.textContent = 'Individual detections could not be listed right now.';
                        return;
                    }
                    leaves.forEach(leaf => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        const stamp = new Date(leaf.properties.time);
                        button.textContent = stamp.toLocaleTimeString('en-ZA', {
                            timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit',
                            second: '2-digit', hourCycle: 'h23'
                        }) + ' · ' + Number(leaf.geometry.coordinates[1]).toFixed(3) + ', ' +
                            Number(leaf.geometry.coordinates[0]).toFixed(3);
                        button.style.display = 'block';
                        button.style.width = '100%';
                        button.style.marginTop = '5px';
                        button.style.padding = '5px 7px';
                        button.style.border = '1px solid rgba(139,53,201,.35)';
                        button.style.borderRadius = '4px';
                        button.style.background = 'rgba(139,53,201,.10)';
                        button.style.color = 'inherit';
                        button.style.textAlign = 'left';
                        button.style.font = 'inherit';
                        button.style.cursor = 'pointer';
                        button.addEventListener('click', () => {
                            clusterPopup.remove();
                            showLightningDetail(leaf);
                        });
                        popup.appendChild(button);
                    });
                    if (!leaves.length) detail.textContent = 'No individual detections in this cluster.';
                    else if (Number(feature.properties.point_count) > leaves.length) {
                        const more = document.createElement('div');
                        more.textContent = 'Showing the first ' + leaves.length + ' detections.';
                        popup.appendChild(more);
                    }
                });
            });
            map.on('click', 'gaugeiq-lightning-points', event => {
                const feature = event.features?.[0];
                if (feature) showLightningDetail(feature);
            });
            map.on('mouseenter', 'gaugeiq-lightning-points', () => { map.getCanvas().style.cursor = 'pointer'; });
            map.on('mouseleave', 'gaugeiq-lightning-points', () => { map.getCanvas().style.cursor = ''; });
            lightningSourceReady = true;
            updateLightningToggle();
            ensureLightningTopmost();
        }

        async function refreshLightningData() {
            if (!mapStyleReady || document.visibilityState !== 'visible') return;

            // A suspended mobile tab can pause timers while its previous request
            // is still marked active. On resume, retire that request and start clean.
            if (lightningRefreshInProgress && lightningRefreshStartedAt &&
                Date.now() - lightningRefreshStartedAt > 20000) {
                if (lightningRequestTimeout !== null) window.clearTimeout(lightningRequestTimeout);
                lightningRequestTimeout = null;
                if (lightningRequestController) lightningRequestController.abort();
                lightningRequestController = null;
                lightningRequestToken++;
                lightningRefreshInProgress = false;
            }
            if (lightningRefreshInProgress) return;

            lightningRefreshInProgress = true;
            lightningRefreshStartedAt = Date.now();
            const requestToken = ++lightningRequestToken;
            const controller = new AbortController();
            lightningRequestController = controller;
            updateLightningHealth('checking', 'Checking the observed MTG-LI feed…');
            lightningRequestTimeout = window.setTimeout(() => controller.abort(), 15000);
            try {
                const response = await fetch('/api/weather-map-lightning.php?location_id=' +
                    encodeURIComponent(activeLocationId), {
                        cache: 'no-store',
                        signal: controller.signal
                    });
                if (requestToken !== lightningRequestToken) return;
                if (!response.ok) {
                    let message = 'Lightning feed request failed (HTTP ' + response.status + ').';
                    try {
                        const errorPayload = await response.json();
                        if (errorPayload.message) message = errorPayload.message;
                    } catch (error) {}
                    throw new Error(message);
                }
                const payload = await response.json();
                if (requestToken !== lightningRequestToken) return;
                if (!Array.isArray(payload.detections)) {
                    throw new Error(payload.message || 'Lightning feed returned an invalid response.');
                }
                lightningDetections = payload.detections;
                const source = map.getSource('gaugeiq-lightning-source');
                if (source) source.setData(lightningFeatureCollection(lightningDetections));
                updateLightningHealth(payload.feed_status === 'online' ? 'online' : 'delay',
                    'MTG-LI coverage end: ' + String(payload.source_coverage_end || 'unavailable') +
                    ' · ' + Number(payload.count || 0) + ' detections in this region');
            } catch (error) {
                if (requestToken !== lightningRequestToken) return;
                updateLightningHealth('offline',
                    error?.name === 'AbortError'
                        ? 'Lightning request timed out after 15 seconds. The next check will retry.'
                        : (error?.message || 'Observed lightning feed unavailable'));
            } finally {
                if (requestToken === lightningRequestToken) {
                    if (lightningRequestTimeout !== null) window.clearTimeout(lightningRequestTimeout);
                    lightningRequestTimeout = null;
                    lightningRequestController = null;
                    lightningRefreshStartedAt = 0;
                    lightningRefreshInProgress = false;
                }
            }
        }

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'visible' || !lightningSourceReady) return;
            if (lightningRefreshInProgress && lightningRefreshStartedAt &&
                Date.now() - lightningRefreshStartedAt > 20000) {
                if (lightningRequestTimeout !== null) window.clearTimeout(lightningRequestTimeout);
                lightningRequestTimeout = null;
                if (lightningRequestController) lightningRequestController.abort();
                lightningRequestController = null;
                lightningRequestToken++;
                lightningRefreshInProgress = false;
                lightningRefreshStartedAt = 0;
            }
            refreshLightningData();
        });

        if (lightningToggle) {
            lightningToggle.addEventListener('click', () => {
                lightningEnabled = !lightningEnabled;
                try { localStorage.setItem(lightningStorageKey, lightningEnabled ? '1' : '0'); } catch (error) {}
                updateLightningToggle();
            });
        }

        function updatePrecipitationVisibility() {
            if (precipitationToggle) {
                precipitationToggle.setAttribute('aria-pressed', precipitationEnabled ? 'true' : 'false');
                precipitationToggle.setAttribute('aria-label', (precipitationEnabled ? 'Hide' : 'Show') + ' satellite precipitation layer');

            }
            activeLayers.forEach((id, index) => {
                if (activeLayerVariables[index] !== 'precipitation' || !map.getLayer(id)) return;
                map.setPaintProperty(id, 'raster-opacity',
                    precipitationEnabled ? (activeLayerOpacities[index] ?? 1) : 0);
            });
            animationLayers.forEach(item => {
                if (item.variable !== 'precipitation' || !map.getLayer(item.id)) return;
                map.setPaintProperty(item.id, 'raster-opacity',
                    precipitationEnabled ? (item.currentOpacity ?? 0) : 0);
            });
        }

        if (precipitationToggle) {
            precipitationToggle.addEventListener('click', () => {
                precipitationEnabled = !precipitationEnabled;
                try { localStorage.setItem(precipitationStorageKey, precipitationEnabled ? '1' : '0'); } catch (error) {}
                updatePrecipitationVisibility();
            });
        }
        updatePrecipitationVisibility();

        function updateServerStatus(state) {
            if (!serverStatus) return;
            mapTileState = state;
            const satelliteIndicator = document.getElementById('topSatelliteStatus');
            const syncSatelliteIndicator = (online, message, label = online ? 'online' : 'offline') => {
                if (!satelliteIndicator) return;
                satelliteIndicator.classList.toggle('is-on', online);
                satelliteIndicator.classList.toggle('is-error', !online);
                satelliteIndicator.setAttribute('aria-label', 'Satellite imagery feed ' + label);
                satelliteIndicator.title = message;
            };
            serverStatus.classList.remove('is-online', 'is-offline', 'is-checking', 'is-loading', 'is-delay');
            if (serverStatus.dataset.prefetchDelay === 'true') {
                serverStatus.classList.add('is-delay');
                serverStatus.textContent = 'DELAY';
                syncSatelliteIndicator(false, 'Satellite imagery feed delayed', 'delayed');
                return;
            }
            const displayState = state === 'checking' ? 'loading' : state;
            serverStatus.dataset.mapState = displayState;
            const observationAgeMs = latestObservationTimestamp > 0
                ? Date.now() - latestObservationTimestamp
                : 0;
            const observationDelayed = displayState === 'online' &&
                latestObservationTimestamp > 0 &&
                observationAgeMs >= 2 * 60 * 60 * 1000;
            if (observationDelayed) {
                serverStatus.classList.add('is-delay');
                serverStatus.textContent = 'DELAY';
                syncSatelliteIndicator(false, 'Satellite observation is more than 2 hours old', 'delayed');
                return;
            }
            serverStatus.classList.add('is-' + displayState);
            serverStatus.textContent = displayState === 'online' ? 'Online'
                 : displayState === 'offline' ? 'Observation tiles unavailable'
                : 'Loading…';
            if (displayState === 'online') {
                syncSatelliteIndicator(true, 'Satellite imagery tiles loaded successfully');
            } else if (displayState === 'offline') {
                syncSatelliteIndicator(false, 'Satellite imagery tiles unavailable');
            }
        }

        function setStatus(message) {
            // Loading and progress are represented by the toolbar status badge.
            // Keep this compatibility hook inert so no overlay covers the map.
            if (status) status.hidden = true;
        }

        function updateEumetsatHealth(schedule) {
            const card = document.getElementById('eumetsatHealth');
            const overall = document.getElementById('eumetsatHealthOverall');
            const summary = document.getElementById('eumetsatHealthSummary');
            const checked = document.getElementById('eumetsatHealthChecked');
            const sharedAge = document.getElementById('eumetsatSharedAge');
            const cloudState = document.getElementById('eumetsatCloudState');
            const rainState = document.getElementById('eumetsatRainState');
            const cloudTime = document.getElementById('eumetsatCloudTime');
            const rainTime = document.getElementById('eumetsatRainTime');
            const diagnostics = schedule?.diagnostics || {};
            const latest = diagnostics.latestByLayer || {};
            const now = Date.now();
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
            const feed = (name, timestampValue, stateElement, timeElement) => {
                const timestamp = Date.parse(String(timestampValue || ''));
                if (!Number.isFinite(timestamp)) {
                    if (stateElement) {
                        stateElement.textContent = 'Unavailable';
                        stateElement.className = 'eumetsat-health-feed-state is-unavailable';
                    }
                    if (timeElement) timeElement.textContent = 'Latest observation unavailable';
                    updateMapFeedDot(name, 'offline', name === 'cloud' ? 'Cloud observation unavailable' : 'Rain observation unavailable');
                    return 'unavailable';
                }
                const ageMinutes = Math.max(0, (now - timestamp) / 60000);
                const state = ageMinutes <= 45 ? 'healthy' : ageMinutes <= 90 ? 'delayed' : 'stale';
                if (stateElement) {
                    stateElement.textContent = state === 'healthy' ? 'Operational' : state === 'delayed' ? 'Delayed' : 'Stale';
                    stateElement.className = 'eumetsat-health-feed-state is-' + state;
                }
                if (timeElement) timeElement.textContent = formatObservation(timestampValue) + ' · ' + formatAge(ageMinutes);
                updateMapFeedDot(name, state === 'healthy' ? 'online' : state === 'delayed' ? 'delay' : 'offline',
                    (name === 'cloud' ? 'Cloud' : 'Rain') + ' observation ' + state + ' · ' + formatAge(ageMinutes));
                return state;
            };
            const cloud = feed('cloud', latest['msg_fes:clm'], cloudState, cloudTime);
            const rain = feed('rain', latest['msg_fes:h60b'], rainState, rainTime);

            // The three map dots report whether each layer is actually available
            // to render, not whether its newest upstream observation is within
            // the freshness threshold. Freshness remains visible in the feed
            // details above, while a published layer stays green when usable.
            const publishedFrames = Array.isArray(schedule?.frames) ? schedule.frames : [];
            const cloudLayerAvailable = publishedFrames.length > 0;
            const rainLayerAvailable = publishedFrames.some(frame => frame?.precipitationAvailable === true);
            updateMapFeedDot('cloud', cloudLayerAvailable ? 'online' : 'offline',
                cloudLayerAvailable ? 'Cloud layer available in published map frames' : 'No published cloud frames available');
            updateMapFeedDot('rain', rainLayerAvailable ? 'online' : 'offline',
                rainLayerAvailable ? 'Precipitation layer available in published map frames' : 'No published precipitation frames available');

            const commonAge = Number(diagnostics.latestCommonAgeMinutes);
            if (sharedAge) sharedAge.textContent = Number.isFinite(commonAge) ? formatAge(commonAge) : 'Unavailable';
            const checkedAt = Date.parse(String(schedule?.refreshedAt || ''));
            if (checked) checked.textContent = Number.isFinite(checkedAt)
                ? (schedule?.sourceMode === 'prepared-cache' ? 'Prepared frames checked · ' : 'Catalogue checked · ') +
                    new Date(checkedAt).toLocaleTimeString('en-ZA', { timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit', hour12: false }) + ' SAST'
                : 'Last checked unavailable';
            if (!card || !overall || !summary) return;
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
        }

        function setEumetsatUnavailable() {
            updateMapFeedDot('cloud', 'offline', 'Cloud catalogue status check failed');
            updateMapFeedDot('rain', 'offline', 'Rain catalogue status check failed');
            const overall = document.getElementById('eumetsatHealthOverall');
            const summary = document.getElementById('eumetsatHealthSummary');
            if (!overall || !summary) return;
            overall.className = 'eumetsat-health-overall is-unavailable';
            overall.textContent = 'Status check failed';
            summary.textContent = 'GaugeIQ could not reach the EUMETSAT observation catalogue. Existing complete map frames remain unchanged.';
        }

        function weatherVariables(selection) {
            return selection === 'precipitation_cloud_cover'
                ? [
                    { variable: 'cloud_cover', opacity: Math.max(0, Math.min(100, Number(appearance.cloudOpacity ?? 100))) / 100 },
                    { variable: 'precipitation', opacity: Math.max(0, Math.min(100, Number(appearance.precipitationOpacity ?? 65))) / 100 }
                ]
                : [{
                    variable: selection,
                    opacity: selection === 'precipitation'
                        ? Math.max(0, Math.min(100, Number(appearance.precipitationOpacity ?? 65))) / 100
                        : selection === 'cloud_cover'
                            ? Math.max(0, Math.min(100, Number(appearance.cloudOpacity ?? 100))) / 100
                            : 1
                }];
        }

        function clearAnimation() {
            animationNetworkProgress = null;
            animationToken++;
            if (animationTimer !== null) {
                clearInterval(animationTimer);
                animationTimer = null;
            }
            animationPausedForMapInteraction = false;
            if (animationLoadTimeout !== null) {
                clearTimeout(animationLoadTimeout);
                animationLoadTimeout = null;
            }
            if (animationLoadPoll !== null) {
                clearInterval(animationLoadPoll);
                animationLoadPoll = null;
            }
            animationLoadError = null;
            animationFrameSourceAdder = null;
            animationLayers.forEach(item => {
                if (map.getLayer(item.id)) map.removeLayer(item.id);
            });
            animationSources.forEach(id => {
                if (map.getSource(id)) map.removeSource(id);
            });
            animationLayers = [];
            animationSources = [];
            animationFrames = [];
            animationSequence = [];
            animationPreparing = false;
            animationCurrentFrame = 0;
            if (map.isStyleLoaded()) {
                activeLayers.forEach((id, index) => {
                    if (map.getLayer(id)) map.setPaintProperty(id, 'raster-opacity',
                        activeLayerVariables[index] === 'precipitation' && !precipitationEnabled ? 0 : (activeLayerOpacities[index] ?? 1));
                });
            }
            animationToggle.disabled = false;
            animationToggle.textContent = 'Play';
            animationToggle.setAttribute('aria-pressed', 'false');
        }

        function isAnimationFrameLoaded(frame) {
            if (!frame) return false;
            const sourceFrames = Array.isArray(frame.blendFrameIds)
                ? animationFrames.filter(source => frame.blendFrameIds.includes(source.id))
                : [frame];
            return sourceFrames.length > 0 && sourceFrames.every(source =>
                source.sourceIds.length > 0 &&
                source.sourceIds.every(id => map.getSource(id) && map.isSourceLoaded(id))
            );
        }

        function selectedAnimationFrames() {
            return animationSequence.length ? animationSequence : animationFrames;
        }

        function updateFrameLabel(index) {
            const frame = selectedAnimationFrames()[index];
            if (!frame) return;
            const label = new Date(frame.time).toLocaleString('en-ZA', { timeZone: 'Africa/Johannesburg',
                weekday: 'short',
                hour: '2-digit',
                minute: '2-digit'
            });
            if (feedDelayLabel || displayedFrameLabel) {
                // Feed delay describes the newest available observation, not the
                // older frame currently being shown during animation playback.
                const latestFrameTimestamp = animationFrames
                    .map(item => typeof item.time === 'number' ? item.time : Date.parse(item.time))
                    .filter(Number.isFinite)
                    .reduce((latest, timestamp) => Math.max(latest, timestamp), 0);
                if (latestFrameTimestamp > 0) {
                    latestObservationTimestamp = latestFrameTimestamp;
                    const delayMinutes = Math.max(0, Math.floor((Date.now() - latestFrameTimestamp) / 60000));
                    const delayText = delayMinutes >= 60
                        ? Math.floor(delayMinutes / 60) + 'h ' + (delayMinutes % 60) + 'm'
                        : delayMinutes + ' min';
                    if (feedDelayLabel) feedDelayLabel.textContent = 'FEED DELAY · ' + delayText;
                    // Re-evaluate against the newest observation, never the older
                    // frame selected for animation, and schedule the exact 45-minute
                    // transition even while playback is paused.
                    if (observationFreshnessTimer !== null) window.clearTimeout(observationFreshnessTimer);
                    const remainingFreshMs = Math.max(0, latestFrameTimestamp + (2 * 60 * 60 * 1000) - Date.now());
                    observationFreshnessTimer = window.setTimeout(() => {
                        observationFreshnessTimer = null;
                        if (mapTileState === 'online') updateServerStatus('online');
                    }, remainingFreshMs + 50);
                    if (mapTileState === 'online') updateServerStatus('online');
                }
                const frameTimestamp = typeof frame.time === 'number' ? frame.time : Date.parse(frame.time);
                if (Number.isFinite(frameTimestamp) && displayedFrameLabel) {
                    displayedFrameLabel.textContent = 'FRAME · ' + new Date(frameTimestamp).toLocaleTimeString('en-ZA', {
                        timeZone: 'Africa/Johannesburg', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
                    }) + ' SAST';
                }

            }
            if (frameTimeLabel && frameProgressBar) {
                frameTimeLabel.textContent = label + (frame.interpolated ? ' · 50:50' : '');
                const frameCount = Math.max(1, selectedAnimationFrames().length);
                const indicatorPosition = ((index + 0.5) / frameCount) * 100;
                frameTimeLabel.style.left = indicatorPosition + '%';
                frameProgressBar.setAttribute('aria-valuemax', String(frameCount));
                frameProgressBar.setAttribute('aria-valuenow', String(index + 1));
                frameProgressBar.setAttribute('aria-valuetext', 'Frame ' + (index + 1) + ' of ' + frameCount + ' · ' + label);
                Array.from(frameProgressBar.children).forEach((step, stepIndex) => {
                    step.classList.toggle('is-complete', stepIndex < index);
                    step.classList.toggle('is-current', stepIndex === index);
                });
            }
        }

        function removeAnimationFrameSources(frame) {
            if (!frame) return;
            frame.layerIds.forEach(id => { if (map.getLayer(id)) map.removeLayer(id); });
            frame.sourceIds.forEach(id => { if (map.getSource(id)) map.removeSource(id); });
            const layerIds = new Set(frame.layerIds), sourceIds = new Set(frame.sourceIds);
            animationLayers = animationLayers.filter(item => !layerIds.has(item.id));
            animationSources = animationSources.filter(id => !sourceIds.has(id));
            frame.layerIds = [];
            frame.sourceIds = [];
        }

        function showFrame(index, transitionDuration = 0, previousIndex = null) {
            const frame = selectedAnimationFrames()[index];
            if (!frame) return;
            const previousFrame = previousIndex === null ? null : selectedAnimationFrames()[previousIndex];
            const blendIds = Array.isArray(frame.blendFrameIds) ? new Set(frame.blendFrameIds) : null;
            animationLayers.forEach(item => {
                if (!map.getLayer(item.id)) return;
                const visible = blendIds ? blendIds.has(item.frameId) : item.frameId === frame.id;
                const fadingOut = Boolean(previousFrame && item.frameId === previousFrame.id && item.frameId !== frame.id);
                item.currentOpacity = visible ? item.opacity * (blendIds ? 0.5 : 1) : 0;
                // Fade the incoming and outgoing observed rasters together. All
                // other frames remain hidden; no synthetic frames are generated.
                const isCrossfadeLayer = transitionDuration > 0 && (visible || fadingOut);
                map.setPaintProperty(item.id, 'raster-opacity-transition', {
                    duration: isCrossfadeLayer ? transitionDuration : 0,
                    delay: 0
                });
                const targetOpacity = fadingOut ? 0 : item.currentOpacity;
                map.setPaintProperty(item.id, 'raster-opacity',
                    item.variable === 'precipitation' && !precipitationEnabled ? 0 : targetOpacity);
            });
            updateFrameLabel(index);
        }

        function runAnimation() {
            const frames = selectedAnimationFrames();
            if (!frames.length || animationTimer !== null) return;

            // A manual restart after a failed frame gets one fresh retry cycle.
            const retryFrame = frames[(animationCurrentFrame + 1) % frames.length];
            if (retryFrame && retryFrame.loadAttempts >= 2 &&
                (retryFrame.loadError || Date.now() - (retryFrame.loadStartedAt || 0) > 45000)) {
                removeAnimationFrameSources(retryFrame);
                retryFrame.loadAttempts = 0;
                retryFrame.loadError = null;
            }

            showFrame(animationCurrentFrame);
            animationToggle.disabled = false;
            animationToggle.textContent = 'Pause';
            animationToggle.setAttribute('aria-pressed', 'true');
            animationTimer = setInterval(() => {
                const nextIndex = (animationCurrentFrame + 1) % frames.length;
                const nextFrame = frames[nextIndex];
                if (!nextFrame) return;

                if (!isAnimationFrameLoaded(nextFrame)) {
                    const age = Date.now() - (nextFrame.loadStartedAt || Date.now());
                    if (nextFrame.loadError || age > 45000) {
                        if ((nextFrame.loadAttempts || 0) < 2) {
                            removeAnimationFrameSources(nextFrame);
                            animationFrameSourceAdder(nextFrame);
                            setStatus('Retrying the next weather frame…');
                        } else {
                            clearInterval(animationTimer);
                            animationTimer = null;
                            animationToggle.textContent = 'Play';
                            animationToggle.setAttribute('aria-pressed', 'false');
                            setStatus('A weather frame could not be loaded. Press Play to retry.');
                        }
                    } else {
                        setStatus(nextFrame.type === 'past'
                            ? 'Loading the next past weather frame…'
                            : 'Loading the next forecast weather frame…');
                    }
                    return;
                }

                // Crossfade only after the incoming observed frame is fully loaded.
                // The transition occupies 30% of the normal frame display interval.
                const previousIndex = animationCurrentFrame;
                animationCurrentFrame = nextIndex;
                showFrame(animationCurrentFrame, ANIMATION_CROSSFADE_MS, previousIndex);
                setStatus('');

            }, ANIMATION_FRAME_INTERVAL_MS);
        }

        async function prepareAnimation(autoStart = true) {
            // Keep the last successfully displayed animation mounted while a
            // replacement is staged. Only discard it after every new frame is ready.
            const previousAnimation = animationFrames.length && animationLayers.length
                ? {
                    frames: animationFrames,
                    sequence: animationSequence,
                    layers: animationLayers,
                    sources: animationSources,
                    currentFrame: animationCurrentFrame,
                    wasPlaying: animationTimer !== null,
                    sourceAdder: animationFrameSourceAdder,
                    loadError: animationLoadError
                }
                : null;

            if (previousAnimation) {
                if (animationTimer !== null) {
                    clearInterval(animationTimer);
                    animationTimer = null;
                }
                if (animationLoadTimeout !== null) {
                    clearTimeout(animationLoadTimeout);
                    animationLoadTimeout = null;
                }
                if (animationLoadPoll !== null) {
                    clearInterval(animationLoadPoll);
                    animationLoadPoll = null;
                }
                animationNetworkProgress = null;
                animationPausedForMapInteraction = false;
                animationToken++;
                animationFrames = [];
                animationSequence = [];
                animationLayers = [];
                animationSources = [];
                animationCurrentFrame = 0;
                animationFrameSourceAdder = null;
                animationLoadError = null;
            } else {
                clearAnimation();
            }

            updateServerStatus('loading');
            const token = animationToken;
            animationPreparing = true;
            animationToggle.disabled = true;
            setStatus(previousAnimation
                ? 'Updating observations · showing the last successful frame…'
                : 'Preparing weather animation frames…');

            const failPreparation = detail => {
                if (token !== animationToken) return;
                if (animationLoadTimeout !== null) {
                    clearTimeout(animationLoadTimeout);
                    animationLoadTimeout = null;
                }
                if (animationLoadPoll !== null) {
                    clearInterval(animationLoadPoll);
                    animationLoadPoll = null;
                }
                animationNetworkProgress = null;
                animationLayers.forEach(item => {
                    if (map.getLayer(item.id)) map.removeLayer(item.id);
                });
                animationSources.forEach(id => {
                    if (map.getSource(id)) map.removeSource(id);
                });
                animationLayers = [];
                animationSources = [];
                animationFrames = [];
                animationSequence = [];
                animationPreparing = false;
                animationFrameSourceAdder = null;
                animationToggle.disabled = false;
                animationToggle.textContent = 'Play';
                animationToggle.setAttribute('aria-pressed', 'false');
                updateServerStatus(previousAnimation ? 'online' : 'offline');

                if (previousAnimation) {
                    animationFrames = previousAnimation.frames;
                    animationSequence = previousAnimation.sequence || previousAnimation.frames;
                    animationLayers = previousAnimation.layers;
                    animationSources = previousAnimation.sources;
                    animationCurrentFrame = previousAnimation.currentFrame;
                    animationFrameSourceAdder = previousAnimation.sourceAdder;
                    animationLoadError = previousAnimation.loadError;
                    showFrame(animationCurrentFrame);
                    const lastFrame = selectedAnimationFrames()[animationCurrentFrame] || selectedAnimationFrames()[0];
                    const lastTime = lastFrame
                        ? new Date(lastFrame.frameTime || lastFrame.time).toLocaleString('en-ZA', { timeZone: 'Africa/Johannesburg' })
                        : 'unknown time';
                    setStatus('Update failed · could not load the new observations. Still showing the last successful frame from ' + lastTime + '.' + (detail ? ' ' + detail : ''));
                    if (previousAnimation.wasPlaying) runAnimation();
                } else {
                    setStatus('Weather observations could not be loaded. No previously loaded frame is available.' + (detail ? ' ' + detail : ''));
                }
            };

            try {
                const scheduleResponse = await fetch('/api/weather-map-frames.php?location_id=' + encodeURIComponent(activeLocationId), { cache: 'no-store' });
                if (!scheduleResponse.ok) throw new Error('The scheduled weather-map frames could not be loaded.');
                const schedule = await scheduleResponse.json();
                updateEumetsatHealth(schedule);
                if (token !== animationToken) return;

                if (!Array.isArray(schedule.frames) || schedule.frames.length < 1 || schedule.frames.length > 4) {
                    throw new Error('The server has not supplied a valid prepared weather animation.');
                }

                // The server's saved Appearance coverage is authoritative. Use
                // the same rectangle that its decoded cache and tile API use,
                // rather than a possibly stale browser-local rectangle.
                const serverRegionBounds = schedule.frames[0]?.regionBounds;
                const validServerRegionBounds = Array.isArray(serverRegionBounds) &&
                    serverRegionBounds.length === 4 && serverRegionBounds.every(value =>
                        Number.isFinite(Number(value))
                    ) &&
                    Number(serverRegionBounds[0]) >= -180 && Number(serverRegionBounds[2]) <= 180 &&
                    Number(serverRegionBounds[1]) >= -85 && Number(serverRegionBounds[3]) <= 85 &&
                    Number(serverRegionBounds[0]) < Number(serverRegionBounds[2]) &&
                    Number(serverRegionBounds[1]) < Number(serverRegionBounds[3]);
                if (!validServerRegionBounds) {
                    throw new Error('The server has not supplied valid prepared weather-map coverage bounds.');
                }
                if (schedule.frames.some(item => !Array.isArray(item.regionBounds) ||
                    item.regionBounds.length !== 4 ||
                    item.regionBounds.some((value, index) =>
                        Math.abs(Number(value) - Number(serverRegionBounds[index])) > 0.000001
                    )
                )) {
                    throw new Error('The scheduled weather frames do not share the same prepared coverage region.');
                }
                applyWeatherRegionBounds(serverRegionBounds.map(Number));
                // Keep the basemap tile requests constrained to the server's
                // authoritative selected weather region, even if local bounds
                // were stale when the map first opened.
                installSatelliteBasemap(weatherRegionBounds);
                // The server region is authoritative for satellite coverage. The
                // optional lightning feed is fetched only while its overlay is enabled.
                map.setMaxBounds([
                    [weatherRegionBounds[0], weatherRegionBounds[1]],
                    [weatherRegionBounds[2], weatherRegionBounds[3]]
                ]);
                applyCoverageZoomLimit();

                const scheduledFrames = schedule.frames.map(item => ({
                    id: item.type + '-' + item.slot,
                    slot: Number(item.slot),
                    type: item.type,
                    time: Date.parse(item.time),
                    frameTime: String(item.time),
                    preparedAt: String(item.preparedAt || ''),
                    cloudStyleVersion: Number(item.cloudStyleVersion || 0),
                    precipitationAvailable: item.precipitationAvailable === true,
                    precipitationSource: item.precipitationSource || null,
                    precipitationThresholdMmPerHour: Number(item.precipitationThresholdMmPerHour || 0),
                    url: item.url,
                    serverProxy: item.serverProxy === true,
                    // All observed frames are rendered only through GaugeIQ's server tile endpoint.
                    forceBrowser: false,
                    usingPreparedTiles: true
                }));
                if (scheduledFrames.some(frame =>
                    !Number.isFinite(frame.time) || frame.type !== 'past' ||
                    !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(frame.frameTime)
                )) {
                    throw new Error('The server returned an invalid EUMETSAT observation frame.');
                }

                const pastFrames = scheduledFrames.filter(frame => frame.type === 'past');
                if (pastFrames.length !== scheduledFrames.length || scheduledFrames.some(frame => frame.type !== 'past')) {
                    throw new Error('The server schedule contains an incomplete or invalid past-frame set.');
                }

                // The rolling observed satellite timeline targets one-hour
                // intervals. If only one frame is available, retain that target
                // rather than falling back to the old three-hourly forecast cadence.
                pastFrames.sort((a, b) => a.time - b.time);
                const chronologicalFrames = [...pastFrames]
                    .sort((a, b) => a.time - b.time);
                chronologicalFrames.forEach((frame, index) => {
                    const neighbour = index === 0
                        ? chronologicalFrames[1]
                        : chronologicalFrames[index - 1];
                    const deltaHours = neighbour
                        ? Math.abs(frame.time - neighbour.time) / 3600000
                        : 1;
                    if (!Number.isFinite(deltaHours) || deltaHours <= 0) {
                        throw new Error('The scheduled weather-map frame interval is invalid.');
                    }
                    frame.deltaTimeHours = deltaHours;
                });

                const variables = weatherVariables('precipitation_cloud_cover');
                const variablesForFrame = frame => variables.filter(item =>
                    item.variable !== 'precipitation' || frame.precipitationAvailable === true
                );
                const buildPreparedTileUrl = (frame, item, z = 0, x = 0, y = 0) => {
                    const tileUrl = new URL('/api/weather-map-observation-tile.php', window.location.origin);
                    tileUrl.searchParams.set('time', frame.frameTime);
                    tileUrl.searchParams.set('location_id', String(activeLocationId));
                    tileUrl.searchParams.set('variable', item.variable);
                    tileUrl.searchParams.set('z', String(z));
                    tileUrl.searchParams.set('x', String(x));
                    tileUrl.searchParams.set('y', String(y));
                    // The prepared marker changes on every rebuild, including
                    // a flush/re-prefetch of the same observation timestamp.
                    if (frame.preparedAt) tileUrl.searchParams.set('v', frame.preparedAt);
                    return tileUrl;
                };

                // Verify tile availability with lightweight HEAD requests. Never
                // fetch image bodies during a schedule check or map re-entry:
                // the browser's versioned GET cache supplies already-downloaded PNGs.
                const probeZoom = 2;
                const probeCount = 2 ** probeZoom;
                const probeCenter = map.getCenter();
                const probeLongitude = Math.max(-180, Math.min(180, probeCenter.lng));
                const probeLatitude = Math.max(-85.05112878, Math.min(85.05112878, probeCenter.lat));
                const probeX = Math.max(0, Math.min(probeCount - 1,
                    Math.floor((probeLongitude + 180) / 360 * probeCount)));
                const probeY = Math.max(0, Math.min(probeCount - 1,
                    Math.floor((1 - Math.asinh(Math.tan(probeLatitude * Math.PI / 180)) / Math.PI) / 2 * probeCount)));
                const verifyPreparedTile = async probeUrl => {
                    let lastFailure = 'The tile verification request failed.';
                    for (let attempt = 1; attempt <= 3; attempt++) {
                        const controller = new AbortController();
                        const timeout = window.setTimeout(() => controller.abort(), 8000);
                        try {
                            const response = await fetch(probeUrl.href, {
                                method: 'HEAD',
                                cache: 'no-store',
                                signal: controller.signal
                            });
                            const contentType = response.headers.get('content-type') || '';
                            if (response.ok && contentType.toLowerCase().includes('image/png')) return;
                            lastFailure = 'HTTP ' + response.status + ' ' +
                                (response.statusText || 'Invalid prepared tile');
                            // A client error is a definitive bad tile address; retrying it
                            // cannot repair the published cache entry.
                            if (response.status >= 400 && response.status < 500) break;
                        } catch (probeError) {
                            lastFailure = probeError?.name === 'AbortError'
                                ? 'Tile verification timed out after 8 seconds.'
                                : (probeError?.message || 'The tile verification request failed.');
                        } finally {
                            window.clearTimeout(timeout);
                        }
                        if (attempt < 3) {
                            await new Promise(resolve => window.setTimeout(resolve, 350 * attempt));
                        }
                    }
                    throw new Error(lastFailure);
                };

                for (const frame of pastFrames) {
                    let failure = null;
                    for (const item of variablesForFrame(frame)) {
                        try {
                            const probeUrl = buildPreparedTileUrl(frame, item, probeZoom, probeX, probeY);
                            await verifyPreparedTile(probeUrl);
                        } catch (probeError) {
                            failure = probeError?.message || 'The tile verification request failed.';
                            break;
                        }
                    }
                    if (failure) {
                        throw new Error('EUMETSAT observation tile verification failed for ' + frame.frameTime + ': ' + failure);
                    }
                }

                animationFrames = [...pastFrames].map(frame => ({
                    ...frame,
                    layerIds: [],
                    sourceIds: []
                }));
                // Animate only the genuine, synchronised observations supplied
                // by the server. Never create synthetic midpoint frames.
                animationSequence = [...animationFrames];
                const addFrameSources = frame => {
                    if (!frame || frame.sourceIds.length) return;
                    variablesForFrame(frame).forEach((item, variableIndex) => {
                        frame.loadAttempts = (frame.loadAttempts || 0) + (variableIndex === 0 ? 1 : 0);
                        frame.loadStartedAt = Date.now();
                        frame.loadError = null;
                        const sourceId = 'gaugeiq-animation-source-' + token + '-' + frame.id + '-a' + frame.loadAttempts + '-' + variableIndex;
                        const layerId = 'gaugeiq-animation-layer-' + token + '-' + frame.id + '-a' + frame.loadAttempts + '-' + variableIndex;
                        let sourceOptions;
                        const tileUrl = buildPreparedTileUrl(frame, item);
                            tileUrl.searchParams.delete('z');
                            tileUrl.searchParams.delete('x');
                            tileUrl.searchParams.delete('y');
                            sourceOptions = {
                                type: 'raster',
                                tiles: [tileUrl.href + '&z={z}&x={x}&y={y}'],
                                tileSize: 512,
                                bounds: weatherRegionBounds,
                                minzoom: 2,
                                maxzoom: 2
                            };
                            frame.usingPreparedTiles = true;
                        map.addSource(sourceId, sourceOptions);
                        map.addLayer({
                            id: layerId,
                            type: 'raster',
                            source: sourceId,
                            paint: {
                                'raster-opacity': item.variable === 'precipitation' && !precipitationEnabled ? 0 : 0.001,
                                'raster-opacity-transition': { duration: 0, delay: 0 }
                            }
                        });

                        animationSources.push(sourceId);
                        frame.sourceIds.push(sourceId);
                        animationLayers.push({ id: layerId, frameId: frame.id, opacity: item.opacity, variable: item.variable, currentOpacity: 0.001 });
                        frame.layerIds.push(layerId);
                    });
                    ensureLightningTopmost();
                };

                animationFrameSourceAdder = addFrameSources;
                animationPreparing = false;
                animationCurrentFrame = 0;
                animationLoadError = null;
                const initialFrame = () => selectedAnimationFrames()[animationCurrentFrame];
                const initialNextFrame = () => selectedAnimationFrames()[(animationCurrentFrame + 1) % selectedAnimationFrames().length];
                // Load one frame at a time. In Combined mode that means only
                // two new raster sources are introduced per step. This limits
                // cold-cache network/decode bursts while all selected animation
                // frames are verified before playback begins.
                const requiredFrames = animationFrames;
                const isFrameLoaded = frame => isAnimationFrameLoaded(frame);
                const formatBytes = bytes => bytes >= 1024 * 1024
                    ? (bytes / (1024 * 1024)).toFixed(1) + ' MB'
                    : bytes >= 1024 ? Math.round(bytes / 1024) + ' KB' : bytes + ' B';
                const updateFrameProgress = (frame, index) => {
                    const loadedSources = frame.sourceIds.filter(id => map.getSource(id) && map.isSourceLoaded(id)).length;
                    const totalSources = frame.sourceIds.length;
                    const network = frame.networkProgress || { started: 0, completed: 0, active: 0, bytes: 0, failed: 0 };
                    // Show exactly one active phase at a time. While requests are
                    // starting or transferring, report Download; once transfer
                    // activity has begun and no requests remain active, report Decoding.
                    const isDownloading = network.active > 0 || network.started === 0;
                    const phase = isDownloading ? 'Download' : 'Decoding';
                    const phaseDetail = isDownloading
                        ? network.active + ' active, ' + network.rangeCompleted + ' range requests complete'
                        : loadedSources + '/' + totalSources + ' sources ready';
                    const transfer = network.bytes ? ' · ' + formatBytes(network.bytes) : '';
                    const failed = network.failed ? ' · ' + network.failed + ' request errors' : '';
                    setStatus('Loading frame ' + (index + 1) + '/' + requiredFrames.length + ' · ' + phase + ' · ' + phaseDetail + transfer + failed);
                };
                animationLoadTimeout = setTimeout(() => {
                    if (token !== animationToken) return;
                    const pendingSources = requiredFrames.flatMap(frame =>
                        frame ? frame.sourceIds.filter(id => !map.getSource(id) || !map.isSourceLoaded(id)) : []
                    );
                    const detail = [
                        animationLoadError,
                        pendingSources.length ? 'Still loading: ' + pendingSources.join(', ') : ''
                    ].filter(Boolean).join(' | ');
                    failPreparation('The new weather frames did not finish loading within three minutes.' + (detail ? ' ' + detail : ''));
                }, 180000);

                const finishPreparation = () => {
                    if (token !== animationToken) return;
                    if (animationLoadTimeout !== null) {
                        clearTimeout(animationLoadTimeout);
                        animationLoadTimeout = null;
                    }
                    if (animationLoadPoll !== null) {
                        clearInterval(animationLoadPoll);
                        animationLoadPoll = null;
                    }
                    animationNetworkProgress = null;
                    activeLayers.forEach(id => {
                        if (map.getLayer(id)) map.setPaintProperty(id, 'raster-opacity', 0);
                    });
                    animationToggle.disabled = false;
                    updateServerStatus('online');
                    showFrame(animationCurrentFrame);

                    // The replacement is now fully loaded and visible; it is safe
                    // to release the previous frame set.
                    if (previousAnimation) {
                        previousAnimation.layers.forEach(item => {
                            if (map.getLayer(item.id)) map.removeLayer(item.id);
                        });
                        previousAnimation.sources.forEach(id => {
                            if (map.getSource(id)) map.removeSource(id);
                        });
                    }
                    setStatus('');
                    if (autoStart) runAnimation();
                };

                const loadFrame = index => {
                    if (token !== animationToken) return;
                    if (index >= requiredFrames.length) {
                        finishPreparation();
                        return;
                    }

                    const frame = requiredFrames[index];
                    frame.networkProgress = {
                        started: 0, completed: 0, active: 0, bytes: 0,
                        metadataStarted: 0, metadataCompleted: 0,
                        rangeStarted: 0, rangeCompleted: 0, failed: 0,
                        onUpdate: () => updateFrameProgress(frame, index)
                    };
                    animationNetworkProgress = frame.networkProgress;
                    updateFrameProgress(frame, index);
                    addFrameSources(frame);
                    const poll = setInterval(() => {
                        if (token !== animationToken) {
                            clearInterval(poll);
                            if (animationLoadPoll === poll) animationLoadPoll = null;
                            return;
                        }
                        if (!isFrameLoaded(frame)) {
                            const age = Date.now() - (frame.loadStartedAt || Date.now());
                            if ((frame.loadError || age > 45000) && (frame.loadAttempts || 0) < 3) {
                                removeAnimationFrameSources(frame);
                                frame.networkProgress = {
                                    started: 0, completed: 0, active: 0, bytes: 0,
                                    metadataStarted: 0, metadataCompleted: 0,
                                    rangeStarted: 0, rangeCompleted: 0, failed: 0,
                                    onUpdate: () => updateFrameProgress(frame, index)
                                };
                                animationNetworkProgress = frame.networkProgress;
                                setStatus('Retrying weather frame ' + (index + 1) + '/' + requiredFrames.length + '…');
                                addFrameSources(frame);
                                updateFrameProgress(frame, index);
                                return;
                            }
                            if ((frame.loadError || age > 45000) && (frame.loadAttempts || 0) >= 3) {
                                clearInterval(poll);
                                if (animationLoadPoll === poll) animationLoadPoll = null;
                                failPreparation('Weather frame ' + (index + 1) + ' could not be loaded after three attempts.');
                                return;
                            }
                            updateFrameProgress(frame, index);
                            return;
                        }
                        clearInterval(poll);
                        if (animationLoadPoll === poll) animationLoadPoll = null;
                        // Give MapLibre a render turn before adding the next
                        // frame's sources, rather than stacking source creation.
                        setStatus('Weather frame ' + (index + 1) + '/' + requiredFrames.length + ' ready…');
                        map.once('render', () => {
                            if (token === animationToken) loadFrame(index + 1);
                        });
                        map.triggerRepaint();
                    }, 300);
                    animationLoadPoll = poll;
                };

                loadFrame(0);
            } catch (error) {
                if (token !== animationToken) return;
                setEumetsatUnavailable();
                failPreparation(error?.message || 'Weather animation could not be prepared.');
            }
        }

        async function resolveCurrentOmUrls(variables) {
            const response = await fetch('/api/weather-map-frames.php?location_id=' + encodeURIComponent(activeLocationId), { cache: 'no-store' });
            if (!response.ok) throw new Error('Observed EUMETSAT weather frames could not be loaded.');
            const schedule = await response.json();
            const frames = Array.isArray(schedule.frames) ? schedule.frames : [];
            if (frames.length < 1 || frames.length > 4) throw new Error('The server has not supplied a valid observed weather animation.');
            const currentFrame = frames.slice().sort((a, b) => Date.parse(b.time) - Date.parse(a.time))[0];
            if (!currentFrame || !Number.isFinite(Date.parse(currentFrame.time))) throw new Error('No usable EUMETSAT observation was found.');
            return variables.map(item => {
                const url = new URL('/api/weather-map-observation-tile.php', window.location.origin);
                url.searchParams.set('time', currentFrame.time);
                url.searchParams.set('location_id', String(activeLocationId));
                url.searchParams.set('variable', item.variable);
                return url.href;
            });
        }

        function addWeatherSources(urls, variables, suffix, opacityScale) {
            const sourceIds = [];
            const layerIds = [];
            variables.forEach((item, index) => {
                const sourceId = 'gaugeiq-weather-source-' + suffix + '-' + index;
                const layerId = 'gaugeiq-weather-layer-' + suffix + '-' + index;
                map.addSource(sourceId, {
                    type: 'raster',
                    tiles: [urls[index] + '&z={z}&x={x}&y={y}'],
                    tileSize: 512,
                    bounds: weatherRegionBounds,
                    minzoom: 2,
                    maxzoom: 2
                });
                map.addLayer({
                    id: layerId,
                    type: 'raster',
                    source: sourceId,
                    paint: { 'raster-opacity': item.variable === 'precipitation' && !precipitationEnabled ? 0 : item.opacity * opacityScale }
                });
                sourceIds.push(sourceId);
                layerIds.push(layerId);
            });
            ensureLightningTopmost();
            return { sourceIds, layerIds };
        }

        function waitForWeatherSources(sourceIds, token, onLoaded, onTimeout) {
            let finished = false;
            const timeout = setTimeout(() => {
                if (finished || token !== weatherLayerToken) return;
                finished = true;
                onTimeout();
            }, 60000);
            const check = () => {
                if (finished) return;
                if (token !== weatherLayerToken) {
                    finished = true;
                    clearTimeout(timeout);
                    return;
                }
                if (sourceIds.every(id => map.isSourceLoaded(id))) {
                    finished = true;
                    clearTimeout(timeout);
                    onLoaded();
                    return;
                }
                map.once('idle', check);
            };
            map.once('idle', check);
        }

        function showWeatherLayer(selection) {
            clearAnimation();
            const token = ++weatherLayerToken;
            activeLayers.forEach(id => {
                if (map.getLayer(id)) map.removeLayer(id);
            });
            activeSources.forEach(id => {
                if (map.getSource(id)) map.removeSource(id);
            });
            activeSources = [];
            activeLayers = [];
            activeLayerOpacities = [];
            activeLayerVariables = [];

            const variables = weatherVariables(selection);
            const isCombined = selection === 'precipitation_cloud_cover';
            let savedSnapshot = null;
            if (isCombined) {
                try {
                    const saved = JSON.parse(localStorage.getItem('gaugeiqWeatherMapCombinedSnapshot') || 'null');
                    if (saved && Array.isArray(saved.urls) && saved.urls.length === variables.length &&
                        Number.isFinite(saved.savedAt)) {
                        savedSnapshot = saved;
                    } else {
                        localStorage.removeItem('gaugeiqWeatherMapCombinedSnapshot');
                    }
                } catch (error) {
                    console.warn('Could not read the saved Combined weather-map snapshot.', error);
                }
            }

            // A saved Combined snapshot may contain frame URLs from an older
            // model run. Do not instantiate its sources until they have been
            // compared with the current server schedule below.
            setStatus(savedSnapshot
                ? 'Checking saved Combined map against the current frame…'
                : 'Loading combined weather layers…');

            if (frameTimeLabel) frameTimeLabel.textContent = 'Weather frames';

            let snapshotMatchesLatest = false;
            (async () => {
                try {
                    const latestUrls = await resolveCurrentOmUrls(variables);
                    if (token !== weatherLayerToken) return;

                    snapshotMatchesLatest = Boolean(savedSnapshot &&
                        savedSnapshot.urls.length === latestUrls.length &&
                        savedSnapshot.urls.every((url, index) => url === latestUrls[index]));

                    if (snapshotMatchesLatest) {
                        const cached = addWeatherSources(savedSnapshot.urls, variables, 'cached-' + token, 1);
                        activeSources = cached.sourceIds;
                        activeLayers = cached.layerIds;
                        activeLayerOpacities = variables.map(item => item.opacity);
                        activeLayerVariables = variables.map(item => item.variable);
                        const ageHours = Math.max(0, Math.floor((Date.now() - savedSnapshot.savedAt) / 3600000));
                        const ageLabel = ageHours < 1 ? 'less than an hour old'
                            : ageHours < 24 ? ageHours + ' hours old'
                            : Math.floor(ageHours / 24) + ' days old';
                        setStatus('Showing saved Combined map · ' + ageLabel + ' · updating…');
                    }

                    // If the saved snapshot belongs to an older run, skip it
                    // entirely so it cannot trigger requests for obsolete .om files.
                    const latest = addWeatherSources(latestUrls, variables, 'latest-' + token, snapshotMatchesLatest ? 0.001 : 1);
                    if (!snapshotMatchesLatest) {
                        activeSources = latest.sourceIds;
                        activeLayers = latest.layerIds;
                        activeLayerOpacities = variables.map(item => item.opacity);
                        activeLayerVariables = variables.map(item => item.variable);
                    }

                    waitForWeatherSources(latest.sourceIds, token, () => {
                        latest.layerIds.forEach((id, index) => {
                            if (map.getLayer(id)) map.setPaintProperty(id, 'raster-opacity',
                                variables[index].variable === 'precipitation' && !precipitationEnabled ? 0 : variables[index].opacity);
                        });

                        if (snapshotMatchesLatest) {
                            activeLayers.forEach(id => {
                                if (map.getLayer(id)) map.removeLayer(id);
                            });
                            activeSources.forEach(id => {
                                if (map.getSource(id)) map.removeSource(id);
                            });
                            activeSources = latest.sourceIds;
                            activeLayers = latest.layerIds;
                            activeLayerOpacities = variables.map(item => item.opacity);
                            activeLayerVariables = variables.map(item => item.variable);
                        }

                        if (isCombined) {
                            try {
                                localStorage.setItem('gaugeiqWeatherMapCombinedSnapshot', JSON.stringify({
                                    urls: latestUrls,
                                    savedAt: Date.now()
                                }));
                            } catch (error) {
                                console.warn('Could not save the Combined weather-map snapshot.', error);
                            }
                        }
                        setStatus('Combined weather layers loaded');
                    }, () => {
                        if (snapshotMatchesLatest) {
                            latest.layerIds.forEach(id => { if (map.getLayer(id)) map.removeLayer(id); });
                            latest.sourceIds.forEach(id => { if (map.getSource(id)) map.removeSource(id); });
                            setStatus('Showing saved Combined map · latest update is taking longer than expected.');
                        } else {
                            setStatus('Weather layer took too long to load. Please try again.');
                        }
                    });
                } catch (error) {
                    if (token !== weatherLayerToken) return;
                    setStatus(snapshotMatchesLatest
                        ? 'Showing saved Combined map · latest update unavailable.'
                        : (error?.message || 'Weather map could not be loaded.'));
                }
            })();
        }

        function toggleAnimation() {
            if (animationPreparing) return;
            if (animationPausedForMapInteraction) {
                animationPausedForMapInteraction = false;
                animationToggle.textContent = 'Play';
                animationToggle.setAttribute('aria-pressed', 'false');
                return;
            }
            if (animationTimer !== null) {
                clearInterval(animationTimer);
                animationTimer = null;
                animationToggle.textContent = 'Play';
                animationToggle.setAttribute('aria-pressed', 'false');
                return;
            }
            if (animationFrames.length && animationLayers.length) {
                runAnimation();
                return;
            }
            prepareAnimation();
        }

        const applyCoverageZoomLimit = () => {
            if (!map) return;
            map.setMinZoom(2);
            map.setMaxZoom(2);
            const currentZoom = map.getZoom();
            if (currentZoom !== 2) {
                map.jumpTo({ zoom: 2 });
            }
        };

        map.on('load', () => {
            mapStyleReady = true;
            // Never restore a globe projection: the coverage is a regional
            // rectangle and must remain a flat Mercator map.
            map.setProjection({ type: 'mercator' });
            applyCoverageZoomLimit();

            // The basemap is clipped to the same selected region as the
            // prepared weather observations; no global basemap coverage is loaded.
            installSatelliteBasemap(weatherRegionBounds);

            // Keep the latest single weather layer visible while the rolling
            // animation (up to four frames) is prepared sequentially. Once every frame is ready,
            // prepareAnimation() starts playback automatically. Sequential loading
            // limits cold-cache network/decode bursts on mobile browsers.
            animationToggle.disabled = true;
            prepareAnimation(true);
            // Start the independent lightning overlay without waiting for the
            // satellite animation's selected prepared observation frames.
            updateLightningToggle();
        });

        // Check the server's published rolling satellite animation periodically.
        // The server prepares new observations in the background; the phone only
        // stages a replacement after all selected published frames are ready.
        let scheduleCheckInProgress = false;
        const checkForNewObservationFrames = async () => {
            if (scheduleCheckInProgress || animationPreparing ||
                document.visibilityState !== 'visible') return;
            scheduleCheckInProgress = true;
            try {
                const response = await fetch('/api/weather-map-frames.php?location_id=' +
                    encodeURIComponent(activeLocationId), { cache: 'no-store' });
                if (!response.ok) {
                    setEumetsatUnavailable();
                    return;
                }
                const schedule = await response.json();
                updateEumetsatHealth(schedule);
                if (!Array.isArray(schedule.frames) || schedule.frames.length < 1 || schedule.frames.length > 4) return;
                // A phone should fetch animation tiles only when the server publishes
                // a frame timestamp that this phone has not already loaded.
                // Marker rebuilds or styling metadata changes for the same
                // timestamps must not trigger a full animation download.
                const displayedObservationTimes = new Set(animationFrames.map(frame =>
                    String(frame.frameTime || frame.time || '')
                ));
                const hasUndownloadedObservation = schedule.frames.some(frame => {
                    const observationTime = String(frame.time || frame.frameTime || '');
                    return observationTime && !displayedObservationTimes.has(observationTime);
                });
                if (hasUndownloadedObservation) {
                    prepareAnimation(true);
                }
            } catch (error) {
                // A not-yet-published server update is retried on the next check;
                // the currently displayed complete animation remains untouched.
            } finally {
                scheduleCheckInProgress = false;
            }
        };
        // Check frequently enough to pick up an admin flush/rebuild promptly.
        // The endpoint is cache-free and only returns a complete published frame set.
        window.setInterval(checkForNewObservationFrames, 60 * 1000);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') checkForNewObservationFrames();
        });
        // Keep the animation running during map zoom and movement.
        // MapLibre can render raster opacity changes while the viewport changes;
        // pausing playback here made zooming appear to stop the animation.
        map.on('error', event => {
            const message = event?.error?.message || 'A map resource failed to load.';
            const sourceId = event?.sourceId || event?.source?.id || '';
            if (String(sourceId).startsWith('gaugeiq-lightning-')) {
                updateLightningHealth('offline', message);
                return;
            }
            if (String(sourceId).startsWith('gaugeiq-animation-source-')) {
                const frame = animationFrames.find(item => item.sourceIds.includes(sourceId));
                if (frame) frame.loadError = message;
                if (animationLoadTimeout !== null) {
                    animationLoadError = (frame ? frame.id + ' · ' : '') + sourceId + ' · ' + message;
                }
            }
            setStatus('Map error' + (sourceId ? ' (' + sourceId + ')' : '') + ': ' + message);
        });
        animationToggle.addEventListener('click', toggleAnimation);

        mapInstance = map;
        window.GaugeIQWeatherMapResize = () => {
            if (!mapInstance) return;
            mapInstance.resize();
            applyCoverageZoomLimit();
        };
        }
    

// Initialise the satellite weather map.
try {
    createMap();
} catch (error) {
    console.error('GaugeIQ weather map initialisation failed:', error);
}
requestAnimationFrame(() => {
    if (window.GaugeIQWeatherMapResize) window.GaugeIQWeatherMapResize();
});
window.addEventListener('resize', () => {
    if (window.GaugeIQWeatherMapResize) window.GaugeIQWeatherMapResize();
});
window.addEventListener('orientationchange', () => {
    setTimeout(() => {
        if (window.GaugeIQWeatherMapResize) window.GaugeIQWeatherMapResize();
    }, 180);
});
