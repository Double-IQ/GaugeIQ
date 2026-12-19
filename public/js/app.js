// Shared, restrained expand/collapse motion for dashboard telemetry cards.
// Content fades first on collapse; the card then resizes. Expansion resizes and fades content in together.
function animateCompactCard(card, content, wasCompact, applyState) {
    if (card.dataset.compactTransition === 'true') return Promise.resolve();
    card.dataset.compactTransition = 'true';
    const startHeight = card.getBoundingClientRect().height;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const duration = 220;

    return new Promise(resolve => {
        const finish = () => {
            delete card.dataset.compactTransition;
            resolve();
        };
        const resize = () => {
            applyState();
            const endHeight = card.getBoundingClientRect().height;
            if (reducedMotion || Math.abs(endHeight - startHeight) < 1 || typeof card.animate !== 'function') {
                finish();
                return;
            }

            card.style.overflow = 'hidden';
            card.style.height = startHeight + 'px';
            card.getBoundingClientRect();
            const animation = card.animate(
                [{ height: startHeight + 'px' }, { height: endHeight + 'px' }],
                { duration, easing: 'cubic-bezier(0.22, 0.61, 0.36, 1)' }
            );
            const clearAnimationStyles = () => {
                card.style.removeProperty('height');
                card.style.removeProperty('overflow');
                finish();
            };
            animation.onfinish = clearAnimationStyles;
            animation.oncancel = clearAnimationStyles;
        };

        if (!wasCompact && content && !reducedMotion && typeof content.animate === 'function') {
            const fade = content.animate(
                [{ opacity: 1 }, { opacity: 0 }],
                { duration: 110, easing: 'ease-out' }
            );
            fade.onfinish = resize;
            fade.oncancel = resize;
        } else {
            resize();
        }

        if (wasCompact && content && !reducedMotion && typeof content.animate === 'function') {
            requestAnimationFrame(() => {
                if (!content.hidden) {
                    content.animate(
                        [{ opacity: 0 }, { opacity: 1 }],
                        { duration: 180, easing: 'ease-out' }
                    );
                }
            });
        }
    });
}

// Credits card uses the same compact footer control as Rainfall Radar and remembers its state.
(() => {
    const creditCards = document.querySelectorAll('.weather-map-credits-card');
    const card = creditCards.length ? creditCards[creditCards.length - 1] : null;
    const toggle = document.getElementById('weatherMapCreditsToggle');
    if (!card || !toggle) return;
    const storageKey = 'gaugeiq.weatherMapCredits.minimized';
    try {
        card.classList.toggle('is-compact', window.localStorage.getItem(storageKey) === 'true');
    } catch (error) {
        // Keep the control usable when browser storage is unavailable.
    }
    const sync = () => {
        const compact = card.classList.contains('is-compact');
        toggle.setAttribute('aria-expanded', compact ? 'false' : 'true');
        toggle.innerHTML = compact
            ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg>'
            : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 10l5-5 5 5"/></svg>';
        toggle.setAttribute('aria-label', (compact ? 'Maximise ' : 'Minimise ') + 'Credits & Data Sources');
        toggle.title = (compact ? 'Maximise ' : 'Minimise ') + 'Credits & Data Sources';
    };
    toggle.addEventListener('click', () => {
        const wasCompact = card.classList.contains('is-compact');
        const viewportTop = toggle.getBoundingClientRect().top;
        const content = card.querySelector('.weather-map-credits-content');
        animateCompactCard(card, content, wasCompact, () => {
            card.classList.toggle('is-compact');
            sync();
        }).then(() => {
            if (wasCompact) {
                const cardTop = card.getBoundingClientRect().top;
                window.scrollTo({ top: window.scrollY + cardTop, behavior: 'instant' });
            } else {
                const adjustment = toggle.getBoundingClientRect().top - viewportTop;
                if (Math.abs(adjustment) > 0.5) window.scrollTo({ top: window.scrollY + adjustment, behavior: 'instant' });
            }
        });
        try {
            window.localStorage.setItem(storageKey, card.classList.contains('is-compact') ? 'true' : 'false');
        } catch (error) {
            // The current-page state still works if browser storage is blocked.
        }
    });
    sync();
})();

// Only reload a resumed dashboard when the hourly cron has stored a newer
// observation since this browser last loaded the dashboard. Reopening the app
// must never initiate a weather-provider refresh.
(() => {
    const screen = document.getElementById('gaugeiqLoadingScreen');
    const message = document.getElementById('gaugeiqLoadingMessage');
    if (!screen) return;

    const minimumVisibleMs = 2000;
    const lastSeenKey = 'gaugeiq-last-seen-monitor-success';
    const monitorTimestamp = document.body?.dataset.monitorLastSuccessAt || '';
    const monitorTime = Date.parse(monitorTimestamp);
    let dismissed = false;
    let reloadStarted = false;
    let hiddenAt = 0;
    let loadingStartedAt = Date.now();

    function rememberCurrentMonitorTime() {
        if (!Number.isFinite(monitorTime)) return;
        try {
            localStorage.setItem(lastSeenKey, monitorTimestamp);
        } catch {
            // Dashboard remains usable when browser storage is unavailable.
        }
    }

    function hasNewCronData(timestamp) {
        const candidateTime = Date.parse(timestamp || '');
        if (!Number.isFinite(candidateTime)) return false;
        try {
            const lastSeen = Date.parse(localStorage.getItem(lastSeenKey) || '');
            return Number.isFinite(lastSeen) && candidateTime > lastSeen;
        } catch {
            return false;
        }
    }

    // Record the cron timestamp represented by this freshly rendered page.
    rememberCurrentMonitorTime();

    function showLoading(text) {
        if (message && text) message.textContent = text;
        loadingStartedAt = Date.now();
        dismissed = false;
        screen.hidden = false;
        screen.style.display = '';
        screen.classList.remove('is-leaving');
        screen.setAttribute('aria-hidden', 'false');
    }

    function dismissLoading() {
        if (dismissed || reloadStarted) return;
        const remaining = minimumVisibleMs - (Date.now() - loadingStartedAt);
        if (remaining > 0) {
            window.setTimeout(dismissLoading, remaining);
            return;
        }
        dismissed = true;
        screen.classList.add('is-leaving');
        window.setTimeout(() => {
            screen.hidden = true;
        }, 180);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => window.setTimeout(dismissLoading, 160), { once: true });
    } else {
        window.setTimeout(dismissLoading, 160);
    }

    async function refreshOnResumeIfCronAdvanced() {
        if (reloadStarted) return;
        try {
            // Read only the cron's last-success timestamp. This endpoint does
            // not contact Open-Meteo or trigger any weather-data collection.
            const response = await fetch('/api/monitor-status.php', { cache: 'no-store' });
            if (!response.ok) return;
            const status = await response.json();
            if (!hasNewCronData(status.last_success_at)) return;

            reloadStarted = true;
            showLoading('New scheduled weather data found…');
            window.setTimeout(() => window.location.reload(), minimumVisibleMs);

            // If the reload stalls, release the overlay. The newer timestamp is
            // deliberately not recorded until the new dashboard has loaded.
            window.setTimeout(() => {
                if (document.visibilityState === 'visible' && !screen.hidden && reloadStarted) {
                    reloadStarted = false;
                    dismissLoading();
                }
            }, minimumVisibleMs + 6000);
        } catch {
            // If the status check is unavailable, keep the currently loaded data.
        }
    }

    window.addEventListener('pageshow', event => {
        if (event.persisted) refreshOnResumeIfCronAdvanced();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            hiddenAt = Date.now();
            return;
        }
        if (document.visibilityState === 'visible' && hiddenAt && Date.now() - hiddenAt >= 30000) {
            refreshOnResumeIfCronAdvanced();
        }
    });

    window.setTimeout(dismissLoading, 4500);
})();

const themeSelect = document.getElementById('themeSelect');
const themeMeta = document.getElementById('themeColorMeta');

function applyTheme(theme) {
    const root = document.documentElement;
    if (theme === 'system') {
        root.removeAttribute('data-theme');
    } else {
        root.dataset.theme = theme;
    }

    const dark = theme === 'dark'
        || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

    // Use the original animated SVGs on dark surfaces and their higher-contrast
    // colour variants on light surfaces. The SVG animation markup is unchanged.
    document.querySelectorAll('img[src*="weather-icons/"]').forEach(image => {
        const source = image.getAttribute('src') || '';
        const match = source.match(/^(.*weather-icons[/])([^/?]+?)(?:-light)?[.]svg(?:[?][^#]*)?$/);
        if (!match) return;
        const baseName = image.dataset.weatherIconBase || match[2];
        image.dataset.weatherIconBase = baseName;
        const themedSource = `${match[1]}${baseName}${dark ? '' : '-light'}.svg?v=20261218-theme-icons`;
        if (source !== themedSource) image.setAttribute('src', themedSource);
    });

    if (themeMeta) {
        themeMeta.setAttribute('content', dark ? '#0b1120' : '#f3f4f6');
    }
}

const savedTheme = localStorage.getItem('gaugeiq-theme') || 'system';
if (themeSelect) {
    themeSelect.value = savedTheme;
    themeSelect.addEventListener('change', () => {
        const theme = themeSelect.value;
        localStorage.setItem('gaugeiq-theme', theme);
        applyTheme(theme);
    });
}

const colorScheme = window.matchMedia('(prefers-color-scheme: dark)');
colorScheme.addEventListener?.('change', () => {
    if ((localStorage.getItem('gaugeiq-theme') || 'system') === 'system') {
        applyTheme('system');
    }
});

applyTheme(savedTheme);

function initClimateGraphSelector() {
    const selector = document.querySelector('.climate-graph-selector');
    const options = [...document.querySelectorAll('[data-climate-graph-option]')];
    const rows = [...document.querySelectorAll('[data-climate-graph]')];
    if (!selector || options.length === 0 || rows.length === 0) return;

    const storageKey = 'gaugeiq-atmospheric-graphs-v1';
    const availableKeys = options.map(option => option.dataset.climateGraphOption);
    let selectedKeys;
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || 'null');
        selectedKeys = Array.isArray(saved)
            ? new Set(saved.filter(key => availableKeys.includes(key)))
            : new Set(availableKeys.filter(key => key !== 'wvi'));
    } catch {
        selectedKeys = new Set(availableKeys.filter(key => key !== 'wvi'));
    }

    const applySelection = () => {
        options.forEach(option => {
            option.checked = selectedKeys.has(option.dataset.climateGraphOption);
        });
        rows.forEach(row => {
            row.hidden = !selectedKeys.has(row.dataset.climateGraph);
        });
    };

    options.forEach(option => {
        option.addEventListener('change', () => {
            const key = option.dataset.climateGraphOption;
            if (option.checked) selectedKeys.add(key);
            else selectedKeys.delete(key);
            try {
                localStorage.setItem(storageKey, JSON.stringify([...selectedKeys]));
            } catch {
                // The current selection still applies for this page view.
            }
            applySelection();
        });
    });

    applySelection();
}

initClimateGraphSelector();


const windGauge = document.querySelector('.wind-hud-vector');
const windCompassStatus = document.getElementById('windCompassStatus');
const windCompassButton = document.getElementById('windCompassButton');
const windCompassHeadingDisplay = windGauge?.querySelector('.wind-hud-compass-heading');

const WIND_COMPASS_STORAGE_KEY = 'gaugeiq-compass-enabled-v2';
// Keep the iOS permission grant separate from the user's on/off preference.
// Disabling the compass must not make the next Enable action request permission again.
const WIND_COMPASS_PERMISSION_KEY = 'gaugeiq-compass-permission-granted-v1';
let windCompassPermissionPreviouslyGranted = false;
try {
    windCompassPermissionPreviouslyGranted = localStorage.getItem(WIND_COMPASS_PERMISSION_KEY) === 'true';
} catch {
    // Permission can still be requested for this session if storage is unavailable.
}
const WIND_COMPASS_SMOOTHING = 0.18;
const WIND_COMPASS_NORTH_BUFFER = 6;

const storedWindCompassState = localStorage.getItem(WIND_COMPASS_STORAGE_KEY);
const windCompassCanRequestPermission = typeof DeviceOrientationEvent !== 'undefined'
    && typeof DeviceOrientationEvent.requestPermission === 'function';
// iOS requires requestPermission() to be called from a user gesture.
// A saved preference therefore restores as a launch prompt; the user taps the
// compass indicator to resume sensor delivery without seeing a new OS prompt.
let windCompassEnabled = !windCompassCanRequestPermission && storedWindCompassState === 'true';
const windCompassOnboarding = document.getElementById('windCompassOnboarding');
let windCompassListening = false;
// Once the browser supplies iOS's native compass heading, ignore fallback alpha
// readings from the parallel absolute-orientation event stream.
let windCompassNativeHeadingSeen = false;
let windCompassHeading = null;
let windCompassTargetHeading = null;
let windCompassRotation = null;
let windCompassAnimationFrame = null;

function normalizeCompassHeading(value) {
    const heading = Number(value);
    if (!Number.isFinite(heading)) return null;
    return ((heading % 360) + 360) % 360;
}

function shortestCompassDelta(from, to) {
    return ((to - from + 540) % 360) - 180;
}

function compassDirectionLabel(degrees) {
    const directions = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
    return directions[Math.round(degrees / 45) % 8];
}

function applyWindCompassHeading(heading) {
    if (!windGauge || !Number.isFinite(heading) || !windCompassEnabled) return;

    const normalized = normalizeCompassHeading(heading);
    if (normalized === null) return;

    windCompassTargetHeading = normalized;

    if (windCompassHeading === null) {
        windCompassHeading = normalized;
        windCompassRotation = normalized;
    }

    if (windCompassAnimationFrame === null) {
        const animate = () => {
            if (!windCompassEnabled || windCompassHeading === null || windCompassTargetHeading === null) {
                windCompassAnimationFrame = null;
                return;
            }

            const delta = shortestCompassDelta(windCompassHeading, windCompassTargetHeading);

            // Keep the displayed heading normalized, but keep the actual
            // compass rotation unwrapped. This prevents a transition such as
            // 5° -> 340° from taking the long way around the circle.
            const nearNorth =
                (windCompassHeading <= WIND_COMPASS_NORTH_BUFFER || windCompassHeading >= 360 - WIND_COMPASS_NORTH_BUFFER) &&
                (windCompassTargetHeading <= WIND_COMPASS_NORTH_BUFFER || windCompassTargetHeading >= 360 - WIND_COMPASS_NORTH_BUFFER);

            const smoothing = nearNorth ? 0.10 : WIND_COMPASS_SMOOTHING;
            const step = delta * smoothing;
            windCompassHeading = normalizeCompassHeading(windCompassHeading + step);
            windCompassRotation += step;

            if (Math.abs(delta) < 0.08) {
                const correction = shortestCompassDelta(windCompassHeading, windCompassTargetHeading);
                windCompassHeading = windCompassTargetHeading;
                windCompassRotation += correction;
            }

            // Rotate the wind vector relative to the phone heading while the
            // glass instrument panel remains fixed in the centre of the card.
            const windNeedle = windGauge.querySelector('.wind-hud-vector-arrow');
            if (windNeedle) {
                const windToDegrees = normalizeCompassHeading(windNeedle.dataset.windToDegrees);
                if (windToDegrees !== null) {
                    const relativeBearing = shortestCompassDelta(windCompassHeading, windToDegrees);
                    windNeedle.setAttribute('transform', 'rotate(' + relativeBearing.toFixed(2) + ' 170 90)');
                }
            }

            const headingDegreesText = Math.round(windCompassHeading) + '°';
            const headingText = headingDegreesText + ' · ' + compassDirectionLabel(windCompassHeading);
            if (windCompassHeadingDisplay) {
                windCompassHeadingDisplay.textContent = headingDegreesText;
                windCompassHeadingDisplay.setAttribute('visibility', 'visible');
            }

            if (windCompassStatus) {
                windCompassStatus.textContent = 'Heading ' + headingText;
            }

            windCompassAnimationFrame = requestAnimationFrame(animate);
        };

        windCompassAnimationFrame = requestAnimationFrame(animate);
    }
}

function handleWindDeviceOrientation(event) {
    if (!windCompassEnabled) return;

    let heading = null;

    const screenAngle = Number(window.screen?.orientation?.angle ?? window.orientation ?? 0);
    const screenOffset = Number.isFinite(screenAngle) ? screenAngle : 0;

    if (Number.isFinite(event.webkitCompassHeading)) {
        // Prefer the iPhone's native compass reading. Once seen, don't let a
        // second orientation event stream overwrite it with a different alpha
        // value and make the dial appear to jump.
        windCompassNativeHeadingSeen = true;
        heading = event.webkitCompassHeading; // Native iOS heading is already the compass heading; do not apply screen rotation twice.
    } else if (!windCompassNativeHeadingSeen && event.absolute === true && Number.isFinite(event.alpha)) {
        // Fallback for devices without a native compass heading. Never use
        // relative alpha because it does not reliably identify geographic north.
        heading = 360 - event.alpha + screenOffset;
    }

    if (heading !== null) {
        applyWindCompassHeading(heading);
    }
}

function updateWindCompassButton() {
    const radarButton = document.getElementById('rainfallRadarCompassButton');
    if (windCompassButton) {
        windCompassButton.setAttribute('aria-pressed', windCompassEnabled ? 'true' : 'false');
        windCompassButton.classList.toggle('is-on', windCompassEnabled);
        windCompassButton.classList.toggle('is-off', !windCompassEnabled);
        windCompassButton.setAttribute('aria-label', windCompassEnabled
            ? 'Compass on. Activate to disable compass'
            : 'Compass off. Activate to enable compass');
        windCompassButton.disabled = !('DeviceOrientationEvent' in window);
    }
    if (radarButton) {
        radarButton.textContent = windCompassEnabled ? 'Disable Compass' : 'Enable Compass';
        radarButton.setAttribute('aria-pressed', windCompassEnabled ? 'true' : 'false');
        radarButton.classList.toggle('is-enabled', windCompassEnabled);
        radarButton.disabled = !('DeviceOrientationEvent' in window);
    }
    if (windCompassStatus && !windCompassEnabled) windCompassStatus.hidden = true;
    if (windCompassOnboarding) {
        let currentStoredCompassState = null;
        try {
            currentStoredCompassState = localStorage.getItem(WIND_COMPASS_STORAGE_KEY);
        } catch {
            // Keep the first-run prompt available if storage is restricted.
        }
        const shouldPrompt = !windCompassEnabled && (
            currentStoredCompassState === null ||
            (windCompassCanRequestPermission && currentStoredCompassState === 'true')
        );
        windCompassOnboarding.hidden = !shouldPrompt;
        if (shouldPrompt) {
            windCompassOnboarding.textContent = windCompassPermissionPreviouslyGranted
                ? 'Tap COMPASS to resume wind direction and rain radar orientation.'
                : 'Tap COMPASS to allow wind direction and rain radar orientation.';
        }
    }
}

async function enableWindCompass() {
    if (!('DeviceOrientationEvent' in window)) {
        if (windCompassStatus) windCompassStatus.textContent = 'Compass unavailable';
        updateWindCompassButton();
        return false;
    }

    try {
        if (typeof DeviceOrientationEvent.requestPermission === 'function') {
            // iOS requires this call from each user-initiated Enable tap to
            // activate sensor delivery. A previous grant is returned silently
            // by iOS; it does not show the permission prompt again.
            const permission = await DeviceOrientationEvent.requestPermission();
            if (permission !== 'granted') {
                throw new Error('Compass permission was not granted.');
            }
            try {
                localStorage.setItem(WIND_COMPASS_PERMISSION_KEY, 'true');
                windCompassPermissionPreviouslyGranted = true;
            } catch {
                // Compass can still work for this session if storage is unavailable.
            }
        }

        windCompassEnabled = true;
        localStorage.setItem(WIND_COMPASS_STORAGE_KEY, 'true');

        if (!windCompassListening) {
            window.addEventListener('deviceorientation', handleWindDeviceOrientation, true);
            window.addEventListener('deviceorientationabsolute', handleWindDeviceOrientation, true);
            windCompassListening = true;
        }

        updateWindCompassButton();
        if (windCompassOnboarding) windCompassOnboarding.hidden = true;
        if (windCompassHeadingDisplay) {
            windCompassHeadingDisplay.textContent = '—';
            windCompassHeadingDisplay.setAttribute('visibility', 'visible');
        }
        if (windCompassStatus) {
            windCompassStatus.hidden = false;
            windCompassStatus.textContent = 'Finding heading…';
        }
        return true;
    } catch (error) {
        if (windCompassStatus) {
            windCompassStatus.hidden = false;
            windCompassStatus.textContent = error instanceof Error ? error.message : 'Compass unavailable';
        }
        if (windCompassOnboarding) {
            windCompassOnboarding.hidden = false;
            windCompassOnboarding.textContent = 'Compass access was not granted. Tap COMPASS to try again.';
        }
        updateWindCompassButton();
        return false;
    }
}

function disableWindCompass() {
    windCompassEnabled = false;
    localStorage.setItem(WIND_COMPASS_STORAGE_KEY, 'false');

    if (windCompassListening) {
        window.removeEventListener('deviceorientation', handleWindDeviceOrientation, true);
        window.removeEventListener('deviceorientationabsolute', handleWindDeviceOrientation, true);
        windCompassListening = false;
    }

    if (windCompassAnimationFrame !== null) {
        cancelAnimationFrame(windCompassAnimationFrame);
        windCompassAnimationFrame = null;
    }

    windCompassNativeHeadingSeen = false;
    windCompassHeading = null;
    windCompassTargetHeading = null;
    windCompassRotation = null;

    // Return the vector to its north-up, absolute-bearing orientation.
    const windNeedle = windGauge?.querySelector('.wind-hud-vector-arrow');
    if (windNeedle) {
        const windToDegrees = normalizeCompassHeading(windNeedle.dataset.windToDegrees);
        if (windToDegrees !== null) {
            windNeedle.setAttribute('transform', 'rotate(' + windToDegrees.toFixed(2) + ' 170 90)');
        }
    }

    if (windCompassHeadingDisplay) windCompassHeadingDisplay.setAttribute('visibility', 'hidden');
    if (windCompassStatus) windCompassStatus.hidden = true;
    updateWindCompassButton();
}

if (windGauge) {
    const initialWindNeedle = windGauge.querySelector('.wind-hud-vector-arrow');
    if (initialWindNeedle) {
        const windToDegrees = normalizeCompassHeading(initialWindNeedle.dataset.windToDegrees);
        if (windToDegrees !== null) {
            initialWindNeedle.setAttribute('transform', 'rotate(' + windToDegrees.toFixed(2) + ' 170 90)');
        }
    }

    if (windCompassStatus) windCompassStatus.hidden = true;

    const radarCompassButton = document.getElementById('rainfallRadarCompassButton');
    const compassSwitches = [windCompassButton, radarCompassButton].filter(Boolean);
    compassSwitches.forEach(button => {
        button.addEventListener('click', async () => {
            if (windCompassEnabled) {
                disableWindCompass();
                window.dispatchEvent(new Event('gaugeiq-compass-disable'));
            } else if (await enableWindCompass()) {
                window.dispatchEvent(new Event('gaugeiq-compass-enable'));
            }
        });
    });
    updateWindCompassButton();

    if (windCompassEnabled && typeof DeviceOrientationEvent !== 'undefined') {
        // Non-iOS browsers can restore the saved enabled state directly.
        // iOS waits for an Enable-button gesture to activate sensor delivery.
        if (!windCompassListening) {
            window.addEventListener('deviceorientation', handleWindDeviceOrientation, true);
            window.addEventListener('deviceorientationabsolute', handleWindDeviceOrientation, true);
            windCompassListening = true;
        }
        if (windCompassStatus) {
            windCompassStatus.hidden = false;
            windCompassStatus.textContent = 'Restoring compass…';
        }
    }
}

 
const status = document.getElementById('status');
const historyStatus = document.getElementById('historyStatus');

function setTopNotificationStatus(state) {
    const indicator = document.getElementById('topNotificationStatus');
    if (!indicator) return;
    indicator.classList.toggle('is-on', state === 'on');
    indicator.classList.toggle('is-off', state === 'off');
    indicator.classList.toggle('is-error', state === 'error');
    const labels = {
        on: 'Notifications enabled on this device',
        off: 'Notifications not enabled on this device',
        error: 'Notification connection needs repair. Tap for details.'
    };
    const label = labels[state] || labels.off;
    indicator.setAttribute('aria-label', label);
    indicator.title = label;
    indicator.dataset.state = state || 'off';
}

function showNotificationsEnabledUI() {
    setTopNotificationStatus('on');
}

async function getRegistration() {
    if (!('serviceWorker' in navigator)) {
        throw new Error('Service workers are unavailable.');
    }
    return navigator.serviceWorker.ready;
}

function base64UrlToUint8Array(base64UrlData) {
    const padding = '='.repeat((4 - (base64UrlData.length % 4)) % 4);
    const base64 = (base64UrlData + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = atob(base64);
    return Uint8Array.from([...rawData].map(char => char.charCodeAt(0)));
}

async function savePushSubscription(subscription) {
    const saveResponse = await fetch('../api/subscribe.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(subscription.toJSON())
    });
    if (!saveResponse.ok) throw new Error('GaugeIQ could not save this device for notifications.');
}

function pushSubscriptionMatchesKey(subscription, publicKey) {
    const existingKey = subscription?.options?.applicationServerKey;
    if (!existingKey) return false;

    const existingBytes = new Uint8Array(existingKey);
    const expectedBytes = base64UrlToUint8Array(publicKey);
    if (existingBytes.length !== expectedBytes.length) return false;

    return existingBytes.every((value, index) => value === expectedBytes[index]);
}

async function getCurrentPushSubscription(registration, publicKey, replaceMismatch = false) {
    let subscription = await registration.pushManager.getSubscription();

    if (subscription && !pushSubscriptionMatchesKey(subscription, publicKey)) {
        if (!replaceMismatch) return null;

        const removed = await subscription.unsubscribe();
        if (!removed) {
            throw new Error('GaugeIQ could not replace this device’s old notification connection. Please try again.');
        }
        subscription = null;
    }

    if (!subscription && replaceMismatch) {
        subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: base64UrlToUint8Array(publicKey)
        });
    }

    return subscription;
}

async function enablePushNotifications() {
    if (!('PushManager' in window) || !('Notification' in window)) {
        throw new Error('This browser does not support Web Push notifications.');
    }
    if (Notification.permission === 'denied') {
        throw new Error('Notifications are blocked for GaugeIQ. Enable them in iPhone Settings.');
    }

    const response = await fetch('../api/push-config.php', { cache: 'no-store' });
    if (!response.ok) throw new Error('GaugeIQ push notifications are not configured yet.');

    const { publicKey } = await response.json();
    const registration = await getRegistration();
    const subscription = await getCurrentPushSubscription(registration, publicKey, true);
    if (!subscription) throw new Error('GaugeIQ could not create this device’s notification connection.');

    await savePushSubscription(subscription);
    if (status) status.textContent = '';
    showNotificationsEnabledUI();
}

if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('service-worker.js', { updateViaCache: 'none' })
        .then(registration => registration.update())
        .catch(() => {
            status.textContent = 'PWA service worker could not be updated.';
        });
}


const notificationRepairDialog = document.getElementById('notificationRepairDialog');
const notificationRepairButton = document.getElementById('notificationRepairButton');
const notificationRepairClose = document.getElementById('notificationRepairClose');
let notificationRepairRequired = false;

function showNotificationRepairDialog() {
    if (!notificationRepairDialog) return;
    if (typeof notificationRepairDialog.showModal === 'function') {
        if (!notificationRepairDialog.open) notificationRepairDialog.showModal();
    } else {
        notificationRepairDialog.hidden = false;
    }
}

function closeNotificationRepairDialog() {
    if (!notificationRepairDialog) return;
    if (typeof notificationRepairDialog.close === 'function' && notificationRepairDialog.open) {
        notificationRepairDialog.close();
    } else {
        notificationRepairDialog.hidden = true;
    }
}

async function repairPushConnection() {
    if (!notificationRepairRequired || !('Notification' in window) || Notification.permission !== 'granted') {
        throw new Error('Notifications must remain allowed for GaugeIQ in your device settings.');
    }
    if (!('PushManager' in window) || !('serviceWorker' in navigator)) {
        throw new Error('This browser cannot repair the notification connection.');
    }

    const response = await fetch('../api/push-config.php', { cache: 'no-store' });
    if (!response.ok) throw new Error('GaugeIQ could not retrieve its current notification credentials.');
    const { publicKey } = await response.json();
    if (!publicKey) throw new Error('GaugeIQ notification credentials are unavailable.');

    const registration = await getRegistration();
    const subscription = await getCurrentPushSubscription(registration, publicKey, true);
    if (!subscription) throw new Error('GaugeIQ could not create a replacement notification connection.');

    await savePushSubscription(subscription);
    notificationRepairRequired = false;
    if (status) status.textContent = '';
    showNotificationsEnabledUI();
    closeNotificationRepairDialog();
}

if (notificationRepairButton) {
    notificationRepairButton.addEventListener('click', async () => {
        notificationRepairButton.disabled = true;
        notificationRepairButton.textContent = 'Repairing…';
        try {
            await repairPushConnection();
        } catch (error) {
            const message = error instanceof Error ? error.message : 'GaugeIQ could not repair the notification connection.';
            const detail = document.getElementById('notificationRepairError');
            if (detail) {
                detail.textContent = message;
                detail.hidden = false;
            }
        } finally {
            notificationRepairButton.disabled = false;
            notificationRepairButton.textContent = 'Repair connection';
        }
    });
}

if (notificationRepairClose) {
    notificationRepairClose.addEventListener('click', closeNotificationRepairDialog);
}

const topNotificationIndicator = document.getElementById('topNotificationStatus');
if (topNotificationIndicator) {
    topNotificationIndicator.addEventListener('click', () => {
        if (notificationRepairRequired) showNotificationRepairDialog();
    });
}

async function showAlertsOnIfAlreadyEnabled() {
    setTopNotificationStatus('off');
    if (!('Notification' in window) || !('PushManager' in window) || !('serviceWorker' in navigator)) return;
    if (Notification.permission !== 'granted') return;

    try {
        // Read the existing browser subscription first so the dashboard status
        // does not wait for PHP or the server's push-configuration endpoint.
        const registration = await navigator.serviceWorker.getRegistration();
        const subscription = registration ? await registration.pushManager.getSubscription() : null;
        if (!subscription) {
            notificationRepairRequired = true;
            setTopNotificationStatus('error');
            return;
        }

        showNotificationsEnabledUI();

        // Verify the subscription key in the background. Do not POST an
        // unchanged subscription on every dashboard load.
        const response = await fetch('../api/push-config.php', { cache: 'no-store' });
        if (!response.ok) return;
        const { publicKey } = await response.json();
        if (publicKey && !pushSubscriptionMatchesKey(subscription, publicKey)) {
            notificationRepairRequired = true;
            setTopNotificationStatus('error');
        }
    } catch {
        // A temporary server check failure must not delay or erase the
        // locally confirmed browser notification state.
    }
}

showAlertsOnIfAlreadyEnabled();

function formatChartTime(value, hours, timeZone) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    if (hours === 'all' || hours >= 168) {
        const options = { day: 'numeric', month: 'short' };
        if (timeZone) options.timeZone = timeZone;
        try { return date.toLocaleDateString([], options); }
        catch { return date.toLocaleDateString([], { day: 'numeric', month: 'short' }); }
    }

    const options = { hour: '2-digit', minute: '2-digit', hour12: false };
    if (timeZone) options.timeZone = timeZone;
    try { return date.toLocaleTimeString([], options); }
    catch { return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false }); }
}

function drawChart(canvas, values, unit, decimals = 1, hours = 24, timeZone = null, windThreshold = null) {
    const ctx = canvas.getContext('2d');
    const dpr = window.devicePixelRatio || 1;
    const width = canvas.clientWidth || 600;
    const height = canvas.clientHeight || 220;
    canvas.width = width * dpr;
    canvas.height = height * dpr;
    ctx.scale(dpr, dpr);
    ctx.clearRect(0, 0, width, height);

    const grouped = new Map();
    values.forEach(item => {
        if (!Number.isFinite(item.value)) return;
        const timestamp = new Date(item.time).getTime();
        const key = Number.isFinite(timestamp) ? timestamp : 'invalid-' + grouped.size;
        if (!grouped.has(key)) grouped.set(key, []);
        grouped.get(key).push(item.value);
    });

    const valid = [...grouped.entries()]
        .map(([timestamp, readings]) => ({
            value: readings.reduce((sum, value) => sum + value, 0) / readings.length,
            time: Number.isFinite(timestamp) ? new Date(timestamp).toISOString() : values.find(item => Number.isFinite(item.value))?.time
        }))
        .sort((a, b) => new Date(a.time).getTime() - new Date(b.time).getTime());
    if (valid.length === 0) {
        ctx.fillStyle = getComputedStyle(document.documentElement).getPropertyValue('--muted');
        ctx.font = '14px system-ui';
        ctx.fillText('No history recorded yet.', 16, 32);
        return;
    }

    const styles = getComputedStyle(document.documentElement);
    const text = styles.getPropertyValue('--muted').trim();
    const line = styles.getPropertyValue('--accent').trim();
    const border = styles.getPropertyValue('--border').trim();
    const min = Math.min(...valid.map(item => item.value));
    const max = Math.max(...valid.map(item => item.value));
    const range = max - min || 1;
    const pad = { top: 18, right: 14, bottom: 34, left: 14 };
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;

    ctx.strokeStyle = border;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(pad.left, pad.top + plotH);
    ctx.lineTo(width - pad.right, pad.top + plotH);
    ctx.stroke();

    ctx.lineWidth = 2.5;
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';
    ctx.beginPath();

    const firstTime = new Date(valid[0].time).getTime();
    const lastTime = new Date(valid[valid.length - 1].time).getTime();
    const timeRange = lastTime - firstTime || 1;

    const points = valid.map(item => {
        const timestamp = new Date(item.time).getTime();
        return {
            x: valid.length === 1
                ? pad.left + (plotW / 2)
                : pad.left + ((timestamp - firstTime) / timeRange) * plotW,
            y: pad.top + (1 - ((item.value - min) / range)) * plotH
        };
    });

    if (points.length > 1) {
        // Keep the existing smooth curve, colouring each interval by wind speed
        // when a threshold is supplied for the wind history chart.
        for (let index = 0; index < points.length - 1; index += 1) {
            const current = points[index];
            const next = points[index + 1];
            const previous = points[index - 1] || current;
            const following = points[index + 2] || next;
            const incomingSlope = (next.y - previous.y) / Math.max(1, next.x - previous.x);
            const outgoingSlope = (following.y - current.y) / Math.max(1, following.x - current.x);
            const handle = (next.x - current.x) / 3;
            const cp1 = { x: current.x + handle, y: current.y + incomingSlope * handle };
            const cp2 = { x: next.x - handle, y: next.y - outgoingSlope * handle };

            ctx.beginPath();
            ctx.moveTo(current.x, current.y);
            if (Math.abs(next.y - current.y) < 0.001) {
                ctx.lineTo(next.x, next.y);
            } else {
                ctx.bezierCurveTo(cp1.x, cp1.y, cp2.x, cp2.y, next.x, next.y);
            }
            ctx.strokeStyle = windThreshold !== null
                ? ((valid[index].value + valid[index + 1].value) / 2 < windThreshold ? '#35a7ff' : '#ff9b52')
                : line;
            ctx.stroke();
        }
    }
    if (valid.length === 1) {
        const item = valid[0];
        const x = pad.left + (plotW / 2);
        const y = pad.top + (1 - ((item.value - min) / range)) * plotH;
        ctx.fillStyle = windThreshold !== null
            ? (item.value < windThreshold ? '#35a7ff' : '#ff9b52')
            : line;
        ctx.beginPath();
        ctx.arc(x, y, 5, 0, Math.PI * 2);
        ctx.fill();
    }

    ctx.fillStyle = text;
    ctx.font = '12px system-ui';
    ctx.fillText(max.toFixed(decimals) + unit, pad.left, 13);
    ctx.fillText(min.toFixed(decimals) + unit, pad.left, height - 4);

    const first = valid[0];
    const last = valid[valid.length - 1];
    const firstLabel = formatChartTime(first.time, hours, timeZone);
    const lastLabel = formatChartTime(last.time, hours, timeZone);
    ctx.fillText(firstLabel, pad.left, height - 17);
    const lastWidth = ctx.measureText(lastLabel).width;
    ctx.fillText(lastLabel, width - pad.right - lastWidth, height - 17);
}

function weatherChangeDirectionLabel(delta, unit, positive = 'increased', negative = 'decreased') {
    if (Math.abs(delta) < 0.05) return 'held steady';
    return delta > 0
        ? positive + ' by ' + Math.abs(delta).toFixed(unit === '°C' ? 1 : 1) + unit
        : negative + ' by ' + Math.abs(delta).toFixed(unit === '°C' ? 1 : 1) + unit;
}

const WEATHER_FORMULA_CONFIG = (() => {
    try {
        return JSON.parse(document.body?.dataset.weatherFormulas || '{}');
    } catch {
        return {};
    }
})();
function weatherFormula(key, fallback) {
    const value = Number(WEATHER_FORMULA_CONFIG[key]);
    return Number.isFinite(value) ? value : fallback;
}

const WEATHER_CHANGE_WEIGHTS = {
    pressure: weatherFormula('stability_weight_pressure', 2),
    temperature: weatherFormula('stability_weight_temperature', 1),
    humidity: weatherFormula('stability_weight_humidity', 1),
    windSpeed: weatherFormula('stability_weight_wind_speed', 2),
    windDirection: weatherFormula('stability_weight_wind_direction', 1),
    dewPointSpread: weatherFormula('stability_weight_dew_point_spread', 1),
    rainfall: weatherFormula('stability_weight_rainfall', 2),
    cloudCover: weatherFormula('stability_weight_cloud_cover', 1),
    weatherCode: weatherFormula('stability_weight_weather_code', 1)
};
function weatherNumeric(value) {
    if (value === null || value === undefined || value === '') return null;
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
}

function weatherSeverity(magnitude, trigger, maximum) {
    if (!Number.isFinite(magnitude) || magnitude < trigger) return 0;
    return Math.max(0, Math.min(1, magnitude / maximum));
}

function weatherCircularDifference(a, b) {
    const difference = Math.abs(((a - b) % 360 + 360) % 360);
    return Math.min(difference, 360 - difference);
}

function weatherCodeSeverity(code) {
    if ([95, 96, 99].includes(code)) return 5;
    if ([65, 67, 75, 82, 86].includes(code)) return 4;
    if ([61, 63, 66, 71, 73, 77, 80, 81, 85].includes(code)) return 3;
    if ([45, 48, 51, 53, 55, 56, 57].includes(code)) return 2;
    if ([2, 3].includes(code)) return 1;
    return 0;
}

function weatherReadingTimestamp(item) {
    // Prefer the source's observation timestamp so hourly backfilled estimates
    // remain in their true time window instead of appearing newly created.
    const value = item?.timestamp || item?.observed_at || item?.created_at;
    const timestamp = new Date(value).getTime();
    return Number.isFinite(timestamp) ? timestamp : NaN;
}

function weatherReadingsWindow(readings) {
    const fields = {
        temperature: 'temperature_c',
        dewPoint: 'dew_point_c',
        pressure: 'pressure_hpa',
        humidity: 'humidity_percent',
        wind: 'wind_speed_kmh',
        direction: 'wind_direction_degrees',
        rain: 'rainfall_mm',
        cloud: 'cloud_cover_percent',
        weatherCode: 'weather_code'
    };
    const sorted = readings
        .map(item => {
            const row = { source: item.source ?? null };
            Object.entries(fields).forEach(([key, source]) => { row[key] = weatherNumeric(item[source]); });
            row.time = weatherReadingTimestamp(item);
            return row;
        })
        .filter(row => Number.isFinite(row.time))
        .sort((a, b) => a.time - b.time);

    // Prefer actual live readings at duplicated timestamps and prevent model
    // backfill duplicates from giving one hourly period extra weight.
    const byTime = new Map();
    sorted.forEach(row => {
        const existing = byTime.get(row.time);
        if (!existing ||
            (existing.source === 'Open-Meteo Recent Backfill' && row.source !== 'Open-Meteo Recent Backfill') ||
            existing.source === row.source) {
            byTime.set(row.time, row);
        }
    });
    return [...byTime.values()].sort((a, b) => a.time - b.time);
}

function weatherFieldPair(readings, field) {
    const available = readings.filter(row => row[field] !== null && Number.isFinite(row[field]));
    if (available.length < 2) return null;
    const first = available[0];
    const last = available[available.length - 1];
    const hours = (last.time - first.time) / 3600000;
    if (!Number.isFinite(hours) || hours <= 0) return null;
    return { first: first[field], last: last[field], delta: last[field] - first[field], hours };
}

function weatherGradientScore(valid) {
    // Sum absolute movement between successive observations. Reversals count,
    // and movement is normalised to a three-hour observation window.
    const components = [];
    const add = (key, label, magnitude, trigger, maximum, unit, precision, evidence) => {
        if (!Number.isFinite(magnitude) || !Number.isFinite(trigger) || !Number.isFinite(maximum)) return;
        const severity = weatherSeverity(magnitude, trigger, maximum);
        components.push({
            key, label, weight: WEATHER_CHANGE_WEIGHTS[key],
            severity, magnitude, trigger,
            excess: magnitude - trigger,
            unit, precision, evidence
        });
    };
    const movement = field => {
        const rows = valid.filter(row => Number.isFinite(row[field]));
        if (rows.length < 2) return null;
        let distance = 0;
        for (let i = 1; i < rows.length; i++) distance += Math.abs(rows[i][field] - rows[i - 1][field]);
        const hours = (rows[rows.length - 1].time - rows[0].time) / 3600000;
        return hours > 0 ? { distance, hours, scaled: distance * 3 / hours } : null;
    };

    const pressure = movement('pressure');
    if (pressure) {
        const trigger = weatherFormula('stability_trigger_pressure', 0.3);
        add('pressure', 'Air pressure', pressure.distance / pressure.hours, trigger,
            weatherFormula('stability_max_pressure', 1.5), ' hPa/h', 2,
            'cumulative pressure movement ' + pressure.distance.toFixed(1) + ' hPa');
    }

    const definitions = [
        ['temperature', 'Temperature', 'temperature', 1, 3, '°C', 1],
        ['humidity', 'Humidity', 'humidity', 4, 12, '%', 0],
        ['windSpeed', 'Wind speed', 'wind', 8, 20, ' km/h', 1],
        ['rainfall', 'Rainfall', 'rain', 0.2, 2, ' mm', 2],
        ['cloudCover', 'Cloud cover', 'cloud', 15, 50, '%', 0]
    ];
    definitions.forEach(([key, label, field, fallbackTrigger, fallbackMax, unit, precision]) => {
        const item = movement(field);
        if (!item) return;
        const configKey = {
            temperature: 'temperature', humidity: 'humidity', wind: 'wind_speed',
            rain: 'rainfall', cloud: 'cloud_cover'
        }[field];
        add(key, label, item.scaled,
            weatherFormula('stability_trigger_' + configKey, fallbackTrigger),
            weatherFormula('stability_max_' + configKey, fallbackMax),
            unit, precision,
            'cumulative movement ' + item.distance.toFixed(precision) + unit);
    });

    const directions = valid.filter(row => Number.isFinite(row.direction));
    if (directions.length >= 2) {
        let distance = 0;
        for (let i = 1; i < directions.length; i++) distance += weatherCircularDifference(directions[i - 1].direction, directions[i].direction);
        const hours = (directions[directions.length - 1].time - directions[0].time) / 3600000;
        if (hours > 0) add('windDirection', 'Wind direction', distance * 3 / hours,
            weatherFormula('stability_trigger_wind_direction', 20),
            weatherFormula('stability_max_wind_direction', 90), '°', 1,
            'cumulative shortest-angle movement ' + Math.round(distance) + '°');
    }

    const spreads = valid.filter(row => Number.isFinite(row.temperature) && Number.isFinite(row.dewPoint))
        .map(row => ({ time: row.time, value: row.temperature - row.dewPoint }));
    if (spreads.length >= 2) {
        let distance = 0;
        for (let i = 1; i < spreads.length; i++) distance += Math.abs(spreads[i].value - spreads[i - 1].value);
        const hours = (spreads[spreads.length - 1].time - spreads[0].time) / 3600000;
        if (hours > 0) add('dewPointSpread', 'Temperature/dew-point gap', distance * 3 / hours,
            weatherFormula('stability_trigger_dew_point_spread', 1),
            weatherFormula('stability_max_dew_point_spread', 3), '°C', 1,
            'cumulative gap movement ' + distance.toFixed(1) + '°C');
    }

    const codes = valid.filter(row => Number.isFinite(row.weatherCode));
    if (codes.length >= 2) {
        let distance = 0;
        for (let i = 1; i < codes.length; i++) distance += Math.abs(weatherCodeSeverity(codes[i].weatherCode) - weatherCodeSeverity(codes[i - 1].weatherCode));
        const hours = (codes[codes.length - 1].time - codes[0].time) / 3600000;
        if (hours > 0) add('weatherCode', 'Reported weather condition', distance * 3 / hours,
            weatherFormula('stability_trigger_weather_code', 1),
            weatherFormula('stability_max_weather_code', 5), ' severity steps', 1,
            'cumulative severity-category movement ' + distance.toFixed(1));
    }

    if (components.length < weatherFormula('stability_min_signals', 5)) return { score: null, components, coverage: components.length };
    const availableWeight = components.reduce((sum, component) => sum + component.weight, 0);
    const weightedSeverity = components.reduce((sum, component) => sum + component.weight * component.severity, 0);
    const score = Math.round((10 * weightedSeverity / availableWeight) * 10) / 10;
    components.forEach(component => { component.contribution = 10 * component.weight * component.severity / availableWeight; });
    return { score, components, coverage: components.length, availableWeight, weightedSeverity };
}

function weatherChangeScore(readings) {
    const valid = weatherReadingsWindow(readings);
    if (valid.length < weatherFormula('stability_min_readings', 3)) {
        return { score: null, summary: 'Gathering more readings…', components: [], reasons: [], coverage: 0 };
    }

    const totalHours = (valid[valid.length - 1].time - valid[0].time) / 3600000;
    if (totalHours < weatherFormula('stability_min_hours', 1)) {
        return { score: null, summary: 'Gathering a longer observation window…', components: [], reasons: [], coverage: 0 };
    }

    const gradient = weatherGradientScore(valid);
    if (!Number.isFinite(gradient.score)) {
        return {
            score: null,
            summary: 'Insufficient valid signals to calculate the gradient score (' + gradient.coverage + '/9).',
            components: gradient.components,
            gradientComponents: gradient.components,
            reasons: [],
            coverage: gradient.coverage
        };
    }

    // WVI is calculated exclusively from cumulative gradient movement.
    const score = gradient.score;
    const components = gradient.components;
    const availableWeight = gradient.availableWeight;
    const weightedSeverity = gradient.weightedSeverity;

    let summary;
    if (score < 2) summary = 'Stable · no material change detected';
    else if (score < 4) summary = 'Minor change in recent conditions';
    else if (score < 6) summary = 'Moderate change in recent conditions';
    else if (score < 8) summary = 'Significant change in recent conditions';
    else summary = 'Very significant change in recent conditions';

    return {
        score, gradientScore: gradient.score, summary, components,
        gradientComponents: gradient.components, coverage: components.length,
        availableWeight, weightedSeverity,
        reasons: components.filter(component => component.severity > 0)
            .sort((a, b) => b.contribution - a.contribution)
    };
}

function weatherConditionsTrend(readings) {
    const valid = weatherReadingsWindow(readings);
    if (valid.length < weatherFormula('trend_min_readings', 3) || (valid[valid.length - 1].time - valid[0].time) < weatherFormula('trend_min_hours', 1) * 3600000) {
        return { score: null, label: 'Gathering readings…', arrow: '→', reasons: [], mixed: false };
    }

    let score = 0;
    const reasons = [];
    const addSignal = (strength, worsening, improving, weight, label) => {
        if (strength === null || strength === 0) return;
        const value = strength * weight;
        score += value;
        reasons.push({ label, direction: value > 0 ? 'worsening' : 'improving', points: value, weight, explanation: value > 0 ? worsening : improving });
    };

    const pressure = weatherFieldPair(valid, 'pressure');
    if (pressure) {
        const rate = pressure.delta / pressure.hours;
        if (rate <= -weatherFormula('trend_pressure_threshold', 0.3)) addSignal(1, 'Pressure is falling, which can precede unsettled weather.', 'Pressure is rising, which can support more settled weather.', weatherFormula('trend_pressure_weight', 2), 'Pressure');
        else if (rate >= weatherFormula('trend_pressure_threshold', 0.3)) addSignal(-1, 'Pressure is falling, which can precede unsettled weather.', 'Pressure is rising, which can support more settled weather.', weatherFormula('trend_pressure_weight', 2), 'Pressure');
    }

    const rain = weatherFieldPair(valid, 'rain');
    if (rain) {
        const scaled = rain.delta * 6 / rain.hours;
        if (rain.first < weatherFormula('trend_rain_onset', 0.2) && rain.last >= weatherFormula('trend_rain_onset', 0.2)) addSignal(1, 'Rain has appeared in the latest reading.', 'Rainfall has eased or stopped.', weatherFormula('trend_rain_weight', 2), 'Rainfall');
        else if (scaled >= weatherFormula('trend_rain_change_threshold', 0.2)) addSignal(weatherFormula('trend_rain_partial_strength', 0.5), 'The recent rainfall reading has increased.', 'The recent rainfall reading has decreased.', weatherFormula('trend_rain_weight', 2), 'Rainfall');
        else if (scaled <= -weatherFormula('trend_rain_change_threshold', 0.2)) addSignal(-weatherFormula('trend_rain_partial_strength', 0.5), 'The recent rainfall reading has increased.', 'The recent rainfall reading has decreased.', weatherFormula('trend_rain_weight', 2), 'Rainfall');
    }

    const wind = weatherFieldPair(valid, 'wind');
    if (wind) {
        const scaled = wind.delta * 6 / wind.hours;
        if (scaled >= weatherFormula('trend_wind_threshold', 8)) addSignal(1, 'Wind speed is increasing.', 'Wind speed is easing.', weatherFormula('trend_wind_weight', 1), 'Wind speed');
        else if (scaled <= -weatherFormula('trend_wind_threshold', 8)) addSignal(-1, 'Wind speed is increasing.', 'Wind speed is easing.', weatherFormula('trend_wind_weight', 1), 'Wind speed');
    }

    const cloud = weatherFieldPair(valid, 'cloud');
    if (cloud) {
        const scaled = cloud.delta * 6 / cloud.hours;
        if (scaled >= weatherFormula('trend_cloud_threshold', 20)) addSignal(1, 'Cloud cover is increasing.', 'Cloud cover is decreasing.', weatherFormula('trend_cloud_weight', 1), 'Cloud cover');
        else if (scaled <= -weatherFormula('trend_cloud_threshold', 20)) addSignal(-1, 'Cloud cover is increasing.', 'Cloud cover is decreasing.', weatherFormula('trend_cloud_weight', 1), 'Cloud cover');
    }

    const codes = weatherFieldPair(valid, 'weatherCode');
    if (codes) {
        const delta = weatherCodeSeverity(codes.last) - weatherCodeSeverity(codes.first);
        if (delta >= weatherFormula('trend_code_threshold', 1)) addSignal(1, 'The reported weather category has become more severe.', 'The reported weather category has become less severe.', weatherFormula('trend_code_weight', 2), 'Weather code');
        else if (delta <= -weatherFormula('trend_code_threshold', 1)) addSignal(-1, 'The reported weather category has become more severe.', 'The reported weather category has become less severe.', weatherFormula('trend_code_weight', 2), 'Weather code');
    }

    const mixed = reasons.some(reason => reason.points > 0) && reasons.some(reason => reason.points < 0);
    let label = 'Steady';
    let arrow = '→';
    if (score >= weatherFormula('trend_classification_threshold', 2)) { label = 'Worsening'; arrow = '↘'; }
    else if (score <= -weatherFormula('trend_classification_threshold', 2)) { label = 'Improving'; arrow = '↗'; }
    const explanation = mixed && label === 'Steady'
        ? 'Signals are mixed; there is no clear overall trend.'
        : label === 'Steady'
            ? 'No strong directional change is detected in the available readings.'
            : label === 'Worsening'
                ? 'The available signals lean towards more unsettled conditions.'
                : 'The available signals lean towards more settled conditions.';

    return { score, label, arrow, reasons, mixed, explanation };
}

function weatherLocalBaseline(readings, currentScore, latestTime) {
    const windowHours = 3;
    const dayMs = 24 * 60 * 60 * 1000;
    const windowMs = windowHours * 60 * 60 * 1000;
    const historicalScores = [];

    for (let day = 1; day <= weatherFormula('baseline_days', 14); day++) {
        const windowEnd = latestTime - day * dayMs;
        const windowReadings = readings.filter(item => {
            const timestamp = weatherReadingTimestamp(item);
            return Number.isFinite(timestamp) && timestamp >= windowEnd - windowMs && timestamp <= windowEnd;
        });
        const result = weatherChangeScore(windowReadings);
        if (Number.isFinite(result.score)) historicalScores.push(result.score);
    }

    if (historicalScores.length < weatherFormula('baseline_min_windows', 5)) {
        return {
            count: historicalScores.length,
            text: 'Building recent local baseline: ' + historicalScores.length + ' comparable three-hour windows available; at least ' + weatherFormula('baseline_min_windows', 5) + ' are needed.'
        };
    }

    historicalScores.sort((a, b) => a - b);
    const middle = Math.floor(historicalScores.length / 2);
    const median = historicalScores.length % 2
        ? historicalScores[middle]
        : (historicalScores[middle - 1] + historicalScores[middle]) / 2;
    const difference = currentScore - median;
    let comparison = 'within the recent pattern';
    if (difference >= weatherFormula('baseline_deviation', 2)) comparison = 'more change than usual in the recent readings';
    else if (difference <= -weatherFormula('baseline_deviation', 2)) comparison = 'less change than usual in the recent readings';

    return {
        count: historicalScores.length,
        median,
        text: 'Recent local pattern: median ' + median.toFixed(1) + '/10. Current change is ' + comparison + '.'
    };
}

function updateTopWviCircleIndicator(element, score) {
    if (!element) return;
    const fill = element.querySelector('.top-wvi-circle-fill');
    const validScore = Number.isFinite(score) ? Math.max(0, Math.min(10, score)) : null;
    const diameter = validScore === null ? 0 : (validScore / 10) * 100;
    if (fill) { fill.style.width = diameter + '%'; fill.style.height = diameter + '%'; }
    element.dataset.wviBand = validScore === null ? 'unavailable' : (validScore >= 6 ? 'orange' : 'blue');
    element.setAttribute('aria-label', validScore === null ? 'Weather Volatility Index score unavailable' : 'Weather Volatility Index score ' + validScore.toFixed(1) + ' out of 10');
}

function updateWeatherChangeLevel(score, level) {
    const track = document.getElementById('weatherChangeLevel');
    if (!track) return;
    const segments = [...track.children];
    const filled = Number.isFinite(score) ? Math.max(0, Math.min(10, Math.round(score))) : 0;
    track.dataset.level = level || 'unavailable';
    track.setAttribute('aria-label', Number.isFinite(score)
        ? 'WVI level ' + score.toFixed(1) + ' out of 10'
        : 'WVI level unavailable');
    segments.forEach((segment, index) => segment.classList.toggle('is-active', index < filled));
}

function validReadingsForWvi(readings, windowEnd) {
    if (!Number.isFinite(windowEnd) || !Array.isArray(readings)) return [];
    return readings.filter(item => {
        const timestamp = weatherReadingTimestamp(item);
        return Number.isFinite(timestamp) &&
            timestamp >= windowEnd - 3 * 3600000 &&
            timestamp <= windowEnd + 300000;
    });
}

function graphSvgOrCreateDefs(graphLine, svgNamespace) {
    const svg = graphLine.closest('svg');
    let defs = svg ? svg.querySelector('defs') : null;
    if (svg && !defs) {
        defs = document.createElementNS(svgNamespace, 'defs');
        svg.insertBefore(defs, svg.firstChild);
    }
    return defs;
}

function updateAtmosphericWvi(result, readings, referenceTime) {
    const valueElement = document.getElementById('climateWviValue');
    const changeElement = document.getElementById('climateWviChange');
    const gaugeValue = document.getElementById('climateWviGaugeValue');
    const needle = document.getElementById('climateWviNeedle');
    const gaugeEndpoint = document.getElementById('climateWviEndpoint');
    const graphLine = document.getElementById('climateWviLine');
    const graphArea = document.getElementById('climateWviArea');
    const graphGuide = document.getElementById('climateWviGuide');
    const graphStart = document.getElementById('climateWviStart');
    const graphEnd = document.getElementById('climateWviEnd');
    const gauge = document.querySelector('.climate-bar-wvi .climate-mobile-gauge');
    if (!valueElement || !gaugeValue || !needle || !gaugeEndpoint || !graphLine || !graphArea || !graphGuide || !graphStart || !graphEnd) return;

    const score = Number.isFinite(result?.score) ? Math.max(0, Math.min(10, result.score)) : null;
    const wviBand = score !== null && score >= 6 ? 'orange' : 'blue';
    const wviRow = valueElement.closest('.climate-bar-wvi');
    if (wviRow) wviRow.dataset.wviBand = score === null ? 'unavailable' : wviBand;
    const gaugeSegments = wviRow ? wviRow.querySelectorAll('.climate-segment') : [];
    const filledSegments = score === null ? 0 : Math.round((score / 10) * gaugeSegments.length);
    gaugeSegments.forEach((segment, index) => {
        segment.classList.toggle('active', index < filledSegments);
        segment.classList.remove('change', 'warning-zone');
    });
    valueElement.textContent = score === null ? '—' : score.toFixed(1);
    if (changeElement) {
        const previousTime = Number.isFinite(referenceTime) ? referenceTime - 3600000 : NaN;
        const previousReadings = validReadingsForWvi(readings, previousTime);
        const previousScore = previousReadings.length ? weatherChangeScore(previousReadings).score : null;
        const delta = Number.isFinite(score) && Number.isFinite(previousScore) ? score - previousScore : null;
        changeElement.textContent = delta === null ? '—' : (Math.abs(delta) < 0.05 ? '-' : (delta > 0 ? '+' : '') + delta.toFixed(1));
        changeElement.classList.toggle('rise', delta !== null && delta > 0.05);
        changeElement.classList.toggle('fall', delta !== null && delta < -0.05);
        changeElement.classList.toggle('steady', delta !== null && Math.abs(delta) <= 0.05);
        changeElement.classList.toggle('unavailable', delta === null);
        if (wviRow) wviRow.dataset.wviChange = delta === null || Math.abs(delta) <= 0.05 ? 'steady' : (delta > 0 ? 'rise' : 'fall');
        changeElement.setAttribute('aria-label', delta === null ? 'WVI change over the last hour unavailable' : 'WVI change over the last hour ' + delta.toFixed(1));
    }
    if (score === null) {
        gaugeValue.setAttribute('d', 'M 6.71 63.74');
        needle.setAttribute('d', 'M 50 48 L 16.17 60.31');
        gaugeEndpoint.setAttribute('cx', '6.71');
        gaugeEndpoint.setAttribute('cy', '63.74');
    } else {
        const startAngle = 200 * Math.PI / 180;
        const sweepAngle = 220 * Math.PI / 180;
        const angle = startAngle - (sweepAngle * score / 10);
        const endX = 50 + (46 * Math.cos(angle));
        const endY = 48 - (46 * Math.sin(angle));
        const needleX = 50 + (36 * Math.cos(angle));
        const needleY = 48 - (36 * Math.sin(angle));
        const halfWidth = 3.9;
        const perpX = halfWidth * Math.sin(angle);
        const perpY = halfWidth * Math.cos(angle);
        gaugeValue.setAttribute('d', 'M ' + (50 + 46 * Math.cos(startAngle)).toFixed(2) + ' ' + (48 - 46 * Math.sin(startAngle)).toFixed(2) +
            ' A 46 46 0 ' + (sweepAngle * score / 10 > Math.PI ? '1' : '0') + ' 1 ' + endX.toFixed(2) + ' ' + endY.toFixed(2));
        gaugeEndpoint.setAttribute('cx', endX.toFixed(2));
        gaugeEndpoint.setAttribute('cy', endY.toFixed(2));
        needle.setAttribute('d',
            'M ' + (50 + perpX).toFixed(2) + ' ' + (48 + perpY).toFixed(2) +
            ' L ' + needleX.toFixed(2) + ' ' + needleY.toFixed(2) +
            ' L ' + (50 - perpX).toFixed(2) + ' ' + (48 - perpY).toFixed(2) + ' Z'
        );
    }

    const validReadings = Array.isArray(readings) ? readings : [];
    const points = [];
    if (Number.isFinite(referenceTime)) {
        for (let hoursAgo = 24; hoursAgo >= 0; hoursAgo--) {
            const sampleTime = referenceTime - hoursAgo * 3600000;
            const windowReadings = validReadingsForWvi(validReadings, sampleTime);
            const historicalScore = weatherChangeScore(windowReadings).score;
            if (!Number.isFinite(historicalScore)) continue;
            const x = ((24 - hoursAgo) / 24) * 100;
            const y = 22 - (Math.max(0, Math.min(10, historicalScore)) / 10) * 18;
            points.push(x.toFixed(2) + ',' + y.toFixed(2));
        }
    }

    const line = points.join(' ');
    graphLine.setAttribute('points', line);
    graphArea.setAttribute('points', points.length >= 2 ? '0,23.5 ' + line + ' 100,23.5' : '');

    // Colour each part of the WVI history graph by its own score:
    // below 6 is blue; 6 and above is orange.
    const svgNamespace = 'http://www.w3.org/2000/svg';
    let graphDefs = graphSvgOrCreateDefs(graphLine, svgNamespace);
    let graphGradient = graphDefs.querySelector('#wviScoreThresholdGradient');
    if (!graphGradient) {
        graphGradient = document.createElementNS(svgNamespace, 'linearGradient');
        graphGradient.setAttribute('id', 'wviScoreThresholdGradient');
        graphGradient.setAttribute('gradientUnits', 'userSpaceOnUse');
        graphGradient.setAttribute('x1', '0');
        graphGradient.setAttribute('x2', '0');
        graphGradient.setAttribute('y1', '22');
        graphGradient.setAttribute('y2', '4');
        [
            ['0', '#35c4eb'], ['0.5999', '#35c4eb'],
            ['0.6001', '#ffc184'], ['1', '#ffc184']
        ].forEach(([offset, colour]) => {
            const stop = document.createElementNS(svgNamespace, 'stop');
            stop.setAttribute('offset', offset);
            stop.setAttribute('stop-color', colour);
            graphGradient.appendChild(stop);
        });
        graphDefs.appendChild(graphGradient);
    }
    graphLine.style.setProperty('stroke', 'url(#wviScoreThresholdGradient)', 'important');

    // Keep the area fill translucent; the line gradient above stays fully opaque.
    let graphFillGradient = graphDefs.querySelector('#wviScoreThresholdFill');
    if (!graphFillGradient) {
        graphFillGradient = document.createElementNS(svgNamespace, 'linearGradient');
        graphFillGradient.setAttribute('id', 'wviScoreThresholdFill');
        graphFillGradient.setAttribute('gradientUnits', 'userSpaceOnUse');
        graphFillGradient.setAttribute('x1', '0');
        graphFillGradient.setAttribute('x2', '0');
        graphFillGradient.setAttribute('y1', '22');
        graphFillGradient.setAttribute('y2', '4');
        [
            ['0', '#35c4eb', '0.015'],
            ['0.5999', '#35c4eb', '0.09'],
            ['0.6001', '#ffc184', '0.09'],
            ['1', '#ffc184', '0.09']
        ].forEach(([offset, colour, opacity]) => {
            const stop = document.createElementNS(svgNamespace, 'stop');
            stop.setAttribute('offset', offset);
            stop.setAttribute('stop-color', colour);
            stop.setAttribute('stop-opacity', opacity);
            graphFillGradient.appendChild(stop);
        });
        graphDefs.appendChild(graphFillGradient);
    }
    graphArea.style.setProperty('fill', 'url(#wviScoreThresholdFill)', 'important');
    if (points.length) {
        const [startX, startY] = points[0].split(',');
        const [endX, endY] = points[points.length - 1].split(',');
        graphStart.setAttribute('cx', startX);
        graphStart.setAttribute('cy', startY);
        graphEnd.setAttribute('cx', endX);
        graphEnd.setAttribute('cy', endY);
        graphGuide.setAttribute('x1', endX);
        graphGuide.setAttribute('x2', endX);
        graphGuide.setAttribute('y1', endY);
        graphGuide.setAttribute('y2', '23.5');
    }
    graphStart.setAttribute('r', points.length > 1 ? '1' : '0');
    graphEnd.setAttribute('r', points.length > 1 ? '1.6' : '0');
    graphGuide.setAttribute('y1', points.length ? graphEnd.getAttribute('cy') : '23.5');
    const graphSvg = graphLine.closest('svg');
    if (graphSvg) {
        graphSvg.setAttribute('aria-label', points.length >= 2
            ? 'WVI trend over the last 24 hours, based on ' + points.length + ' three-hour rolling scores'
            : 'WVI trend unavailable: insufficient historical readings');
    }
    if (gauge) gauge.setAttribute('aria-label', score === null
        ? 'Weather Volatility Index gauge unavailable'
        : 'Weather Volatility Index ' + score.toFixed(1));
}

async function loadWeatherChange() {
    const scoreElement = document.getElementById('weatherChangeScore');
    const summaryElement = document.getElementById('weatherChangeSummary');
    const reasonsElement = document.getElementById('weatherChangeReasons');
    if (!scoreElement || !summaryElement || !reasonsElement) return;

    try {
        const response = await fetch('../api/history.php?hours=720&include_recent_backfill=1&location=' + encodeURIComponent(document.body?.dataset.locationId || '1'), { cache: 'no-store' });
        if (!response.ok) throw new Error('Unable to load recent readings.');
        const data = await response.json();
        // Treat imported observations and subsequent live cron readings as one
        // continuous observation timeline. Source labels remain available for
        // auditing, but do not determine which weather features may consume data.
        const allReadings = Array.isArray(data.readings) ? data.readings : [];
        // Recent Backfill contains model-derived estimates, not observed weather.
        // Do not let a newer estimate move the six-hour observation window forward
        // and thereby exclude the historical/live observations the cards should use.
        const observedReadings = allReadings.filter(item => item?.source !== 'Open-Meteo Recent Backfill');
        const latestObservedTime = observedReadings.reduce((latest, item) => {
            const timestamp = weatherReadingTimestamp(item);
            return Number.isFinite(timestamp) ? Math.max(latest, timestamp) : latest;
        }, 0);
        const latestAvailableTime = allReadings.reduce((latest, item) => {
            const timestamp = weatherReadingTimestamp(item);
            return Number.isFinite(timestamp) ? Math.max(latest, timestamp) : latest;
        }, 0);
        const responseTime = new Date(data.to || Date.now()).getTime();
        // Prefer the newest actual observation as the window endpoint. Use model
        // estimates only when no observed readings exist at all.
        const referenceTime = latestObservedTime > 0
            ? latestObservedTime
            : (latestAvailableTime > 0
                ? latestAvailableTime
                : (Number.isFinite(responseTime) ? responseTime : Date.now()));
        const latestTime = referenceTime;
        const currentWindowStart = referenceTime - 6 * 60 * 60 * 1000;
        const currentWviWindowStart = referenceTime - 3 * 60 * 60 * 1000;
        const inCurrentWindow = item => {
            const timestamp = weatherReadingTimestamp(item);
            return Number.isFinite(timestamp) && timestamp >= currentWindowStart && timestamp <= referenceTime + 300000;
        };
        const readings = allReadings.filter(inCurrentWindow);
        const result = weatherChangeScore(readings);
        const trend = weatherConditionsTrend(readings);

        // The WVI score, its rolling history line, and Conditions Trend all use
        // the same unified observation set and the same latest-observation time.
        updateAtmosphericWvi(result, allReadings, referenceTime);
        const usedRecentBackfillForScore = false;
        const usedRecentBackfillForTrend = false;
        const baselineElement = document.getElementById('weatherBaselineStatus');
        if (baselineElement && latestTime > 0 && Number.isFinite(result.score)) {
            const baseline = weatherLocalBaseline(allReadings, result.score, latestTime);
            const ageMinutes = Math.max(0, Math.round((Date.now() - latestTime) / 60000));
            baselineElement.textContent = baseline.text + (ageMinutes > 90
                ? ' Latest available observation is about ' + ageMinutes + ' minutes old; the result may be stale.'
                : '');
        } else if (baselineElement) {
            baselineElement.textContent = latestTime > 0
                ? 'Not enough valid observations to compare against the recent local pattern.'
                : 'No observations are available yet to establish a local baseline.';
        }

        const conditionsElement = document.getElementById('weatherConditions');
        const trendIcon = document.getElementById('conditionsTrendIcon');
        const trendSummary = document.getElementById('conditionsTrendSummary');
        const trendLabel = document.getElementById('conditionsTrendLabel');
        const trendReasons = document.getElementById('conditionsTrendReasonItems');

        if (trend.score === null) {
            if (trendSummary) trendSummary.textContent = 'Not enough observations in the latest six-hour window to establish a directional trend yet.';
            if (trendLabel) {
                trendLabel.textContent = 'Gathering readings…';
                trendLabel.dataset.trend = 'unavailable';
            }
            if (trendReasons) trendReasons.innerHTML = '<div class="weather-change-reason">A directional trend needs at least three observations spanning one hour.</div>';
            if (trendIcon) trendIcon.textContent = '→';
            const topTrendSymbol = document.getElementById('topWviTrendSymbol');
            if (topTrendSymbol) { topTrendSymbol.textContent = '→'; topTrendSymbol.setAttribute('aria-label', 'Conditions trend unavailable'); }
            if (conditionsElement) conditionsElement.innerHTML = '<b class="conditions-status gathering" aria-label="Conditions trend unavailable">→</b>';
        } else {
            if (trendIcon) {
                trendIcon.textContent = trend.arrow;
                trendIcon.dataset.trend = trend.label.toLowerCase();
                trendIcon.setAttribute('aria-label', trend.label);
            }
            const topTrendSymbol = document.getElementById('topWviTrendSymbol');
            if (topTrendSymbol) { topTrendSymbol.textContent = trend.arrow; topTrendSymbol.setAttribute('aria-label', 'Conditions trend ' + trend.label); topTrendSymbol.dataset.trend = trend.label.toLowerCase(); }
            if (trendLabel) {
                trendLabel.textContent = trend.label;
                trendLabel.dataset.trend = trend.label.toLowerCase();
            }
            if (trendSummary) trendSummary.textContent = trend.explanation + (usedRecentBackfillForTrend
                ? ' Temporary recent hourly model estimates were used because live readings were insufficient.'
                : '');
            if (trendReasons) {
                trendReasons.innerHTML = trend.reasons.length
                    ? trend.reasons.map(reason => {
                        const explanation = String(reason.explanation || '');
                        const repeatsLabel = explanation.toLowerCase().startsWith(reason.label.toLowerCase() + ' ');
                        const detail = repeatsLabel ? explanation.slice(reason.label.length).trimStart() : explanation;
                        const separator = repeatsLabel ? ' ' : ': ';
                        return '<div class="weather-change-reason"><span><strong>' + reason.label + '</strong>' + separator + detail + '</span></div>';
                    }).join('')
                    : '<div class="weather-change-reason">No pressure, rain, wind, cloud or weather-code signal crossed the current trend thresholds.</div>';
            }
            if (conditionsElement) conditionsElement.innerHTML = '<b class="conditions-status ' + trend.label.toLowerCase() + '" aria-label="Conditions trend ' + trend.label + '">' + trend.arrow + '</b>';
        }

        if (result.score === null) {
            scoreElement.textContent = '—';
            updateWeatherChangeLevel(null, 'unavailable');
            summaryElement.textContent = result.summary + (usedRecentBackfillForScore
                ? ' Recent hourly model estimates were included, but the available signals are still insufficient.'
                : '');
            reasonsElement.replaceChildren(summaryElement);
            reasonsElement.insertAdjacentHTML('beforeend', '<div class="weather-change-reason"><span>GaugeIQ needs at least three observations spanning one hour and at least five of nine valid signals. ' + result.coverage + '/9 signals are available in this window.</span></div>');
            document.getElementById('weatherChangeTrack')?.setAttribute('aria-valuenow', '0');
            document.getElementById('weatherChangeFill')?.style.setProperty('width', '0%');
        } else {
            // The weighted change score is the Weather Volatility Index (WVI):
            // 0 = little recent change; 10 = high recent volatility. Push alerts use this same score.
            const volatilityScore = Math.round(result.score * 10) / 10;
            scoreElement.textContent = volatilityScore.toFixed(1);
            scoreElement.setAttribute('aria-label', 'Weather Volatility Index score ' + volatilityScore.toFixed(1) + ' out of 10');
            updateWeatherChangeLevel(volatilityScore, volatilityScore >= 6 ? 'moderate' : 'high');
            scoreElement.setAttribute('aria-label', 'Weather Volatility Index score ' + volatilityScore.toFixed(1) + ' out of 10');

            let volatilitySummary;
            if (volatilityScore > 8) volatilitySummary = 'Very high volatility · Substantial changes detected';
            else if (volatilityScore > 6) volatilitySummary = 'High volatility · Significant changes detected';
            else if (volatilityScore > 4) volatilitySummary = 'Moderate volatility · Noticeable changes detected';
            else if (volatilityScore > 2) volatilitySummary = 'Low volatility · Only minor changes detected';
            else volatilitySummary = 'Very low volatility · Small change detected';

            const summaryParts = volatilitySummary.split('·');
            const summaryLabel = document.createElement('span');
            summaryLabel.textContent = summaryParts.shift().trim();
            summaryElement.replaceChildren(summaryLabel);
            const summaryDetail = document.createElement('span');
            summaryDetail.className = 'weather-change-summary-change';
            summaryDetail.textContent = summaryParts.join('·').trim() + (usedRecentBackfillForScore
                ? (summaryParts.length ? ' · ' : '') + 'Temporary recent hourly model estimates used because live readings were insufficient.'
                : '');
            if (summaryDetail.textContent) {
                summaryElement.append(document.createTextNode(' · '), summaryDetail);
            }
            const level = volatilityScore >= 7 ? 'low' : volatilityScore >= 6 ? 'moderate' : 'high';
            const topStabilityLabel = document.getElementById('temperatureStabilityLabel');
            if (topStabilityLabel) {
                const stabilitySummaryElement = document.getElementById('temperatureStabilitySummary');
                if (stabilitySummaryElement) {
                    stabilitySummaryElement.textContent = volatilityScore.toFixed(1);
                    stabilitySummaryElement.className = 'temperature-stability-summary';
                    stabilitySummaryElement.dataset.level = level;
                    stabilitySummaryElement.dataset.outlineLevel = volatilityScore >= 7 ? 'low' : volatilityScore >= 6 ? 'moderate' : 'normal';
                }
            }
            scoreElement.dataset.level = level;
            document.getElementById('weatherChangeTrack')?.setAttribute('aria-valuenow', String(volatilityScore));
            const stabilityScoreFill = document.getElementById('weatherChangeFill');
            if (stabilityScoreFill) {
                stabilityScoreFill.style.width = (volatilityScore * 10) + '%';
                stabilityScoreFill.dataset.level = level;
            }
            const reasonsHtml = result.components
                .filter(component => Number.isFinite(component.severity) && component.severity > 0
                    && Number.isFinite(component.excess) && component.excess > 0)
                .sort((a, b) => b.contribution - a.contribution)
                .map(component => {
                    const precision = Number.isFinite(component.precision) ? component.precision : 1;
                    const excess = component.excess.toFixed(precision);
                    return '<div class="weather-change-reason weather-change-excess"><strong>' +
                        component.label + '</strong><span class="weather-change-excess-value">+' +
                        excess + (component.unit || '') + '</span></div>';
                }).join('');
            reasonsElement.replaceChildren(summaryElement);
            if (reasonsHtml) reasonsElement.insertAdjacentHTML('beforeend', reasonsHtml);
            else {
                const quiet = document.createElement('div');
                quiet.className = 'weather-change-reason weather-change-no-excess';
                quiet.textContent = 'No weather signals are above their normal movement thresholds.';
                reasonsElement.appendChild(quiet);
            }
            const stabilityRow = document.querySelector('.temperature-stability-row');
            const thresholdValue = stabilityRow?.dataset.weatherStabilityAlertThreshold;
            const alertThreshold = thresholdValue === undefined || thresholdValue === ''
                ? NaN
                : Number(thresholdValue);
            const warningActive = Number.isFinite(alertThreshold) && volatilityScore >= alertThreshold;
            document.getElementById('temperatureStabilitySummary')?.classList.toggle('warning', warningActive);
        }


    } catch {
        updateAtmosphericWvi(null, [], Date.now());
        scoreElement.textContent = '—';
        summaryElement.textContent = 'Weather Volatility Index (WVI) indicator unavailable.';
        const topStabilityLabel = document.getElementById('temperatureStabilityLabel');
        if (topStabilityLabel) {
            const stabilitySummaryElement = document.getElementById('temperatureStabilitySummary');
            if (stabilitySummaryElement) {
                stabilitySummaryElement.textContent = 'Unavailable';
                stabilitySummaryElement.dataset.level = 'low';
                stabilitySummaryElement.dataset.outlineLevel = 'normal';
                stabilitySummaryElement.classList.remove('warning');
            }
        }
        updateWeatherChangeLevel(null, 'unavailable');
        reasonsElement.replaceChildren(summaryElement);
        reasonsElement.insertAdjacentHTML('beforeend', '<div class="weather-change-reason">Recent readings could not be loaded. The meters have not been calculated.</div>');
        const trendSummary = document.getElementById('conditionsTrendSummary');
        const trendLabel = document.getElementById('conditionsTrendLabel');
        const trendReasons = document.getElementById('conditionsTrendReasonItems');
        if (trendSummary) trendSummary.textContent = 'Recent readings could not be loaded, so the trend cannot be assessed.';
        if (trendLabel) {
            trendLabel.textContent = 'Unavailable';
            trendLabel.dataset.trend = 'unavailable';
        }
        if (trendReasons) trendReasons.innerHTML = '';
        const conditionsElement = document.getElementById('weatherConditions');
        if (conditionsElement) conditionsElement.innerHTML = '<b class="conditions-status unavailable" aria-label="Conditions trend unavailable">→</b>';
    }
}


async function selectDashboardLocation(locationId, location, reloadAfterSync = false) {
    const selector = document.getElementById('weatherLocationSelect');
    const name = document.getElementById('dashboardLocationName');
    if (locationId === 'server-current') {
        location = {
            name: selector?.dataset.serverLocationName || selector?.dataset.configLocationName || 'Configured GaugeIQ location',
            latitude: Number(selector?.dataset.serverLatitude),
            longitude: Number(selector?.dataset.serverLongitude),
            timezone: selector?.dataset.serverTimezone || selector?.dataset.configTimezone || 'auto'
        };
    }
    if (!location || !Number.isFinite(Number(location.latitude)) || !Number.isFinite(Number(location.longitude))) {
        if (name) name.textContent = 'Location coordinates unavailable';
        return;
    }
    if (name) name.textContent = 'Loading ' + location.name + '…';
    try {
        const syncEndpoint = selector?.dataset.locationSyncEndpoint;
        const csrf = selector?.dataset.locationCsrf;
        if (!syncEndpoint || !csrf) throw new Error('Location sync is not configured. Reload GaugeIQ and try again.');
        const serverCoordinatesChanged =
            Number(selector?.dataset.serverLatitude) !== Number(location.latitude) ||
            Number(selector?.dataset.serverLongitude) !== Number(location.longitude);
        const syncResponse = await fetch(syncEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            body: JSON.stringify({
                csrf,
                name: String(location.name || 'Saved location').slice(0, 120),
                latitude: Number(location.latitude),
                longitude: Number(location.longitude),
                timezone: String(location.timezone || 'auto').slice(0, 80)
            })
        });
        const syncResult = await syncResponse.json();
        if (!syncResponse.ok || !syncResult.success) {
            throw new Error(syncResult.error || 'Unable to sync this location to the server; cron will keep using the previous location.');
        }
        if (selector) {
            selector.dataset.serverLatitude = String(location.latitude);
            selector.dataset.serverLongitude = String(location.longitude);
            selector.dataset.serverLocationName = String(location.name || 'Saved location');
            selector.dataset.serverTimezone = String(location.timezone || 'auto');
        }
        // Weather observations are captured by the scheduled server cron only.
        // Reload to display the latest stored reading; never fetch live weather here.
        window.location.reload();
        return;
    } catch (error) {
        if(name)name.textContent=location.name+' · dashboard refresh failed';
        const status=document.getElementById('localWeatherStatus');
        if(status){status.textContent=error.message||'Unable to load location.';status.dataset.state='error';}
    }
}
window.GaugeIQSelectDashboardLocation = selectDashboardLocation;

async function loadHistory(hours = 24) {
    if (!historyStatus) return;

    historyStatus.textContent = 'Loading history…';

    try {
        const requestedHours = Math.min(720, Math.max(1, Number(hours) || 24));
        const response = await fetch('../api/history.php?hours=' + encodeURIComponent(requestedHours) + '&location=' + encodeURIComponent(document.body?.dataset.locationId || '1'), { cache: 'no-store' });
        if (!response.ok) throw new Error('History unavailable.');
        const data = await response.json();
        const readings = Array.isArray(data.readings) ? data.readings : [];
        const chartTimezone = document.querySelector('.history-card')?.dataset.historyTimezone || null;

        const charts = [
            ['pressureChart', readings.map(r => ({ value: r.pressure_hpa == null ? NaN : Number(r.pressure_hpa), time: r.timestamp || r.observed_at })), ' hPa', 1],
            ['humidityChart', readings.map(r => ({ value: r.humidity_percent == null ? NaN : Number(r.humidity_percent), time: r.timestamp || r.observed_at })), '%', 0],
            ['windChart', readings.map(r => ({ value: r.wind_speed_kmh == null ? NaN : Number(r.wind_speed_kmh), time: r.timestamp || r.observed_at })), ' km/h', 1, 15]
        ];

        charts.forEach(([id, values, unit, decimals, windThreshold = null]) => {
            const canvas = document.getElementById(id);
            if (canvas) drawChart(canvas, values, unit, decimals, hours, chartTimezone, windThreshold);
        });

        const rangeLabel = hours >= 720 ? '30 days' : hours === 168 ? '7 days' : hours + ' hours';
        historyStatus.textContent = readings.length
            ? rangeLabel.charAt(0).toUpperCase() + rangeLabel.slice(1) + ' · ' + readings.length + ' server readings'
            : 'No server readings have been recorded for this time range yet.';

        const title = document.getElementById('historyTitle');
        if (title) title.textContent = 'History · ' + rangeLabel;
    } catch (error) {
        historyStatus.textContent = error instanceof Error && error.message
            ? error.message
            : 'Historical readings are currently unavailable.';
    }
}

window.GaugeIQLoadHistory = loadHistory;

document.querySelectorAll('.history-range-button').forEach(button => {
    button.addEventListener('click', () => {
        if (button.hidden) return;
        document.querySelectorAll('.history-range-button').forEach(item => item.classList.remove('active'));
        button.classList.add('active');
        loadHistory(Math.min(720, Number(button.dataset.hours) || 24));
    });
});

const conditionsTrendReasonsToggle = document.getElementById('conditionsTrendReasonsToggle');
const conditionsTrendReasonsPanel = document.getElementById('conditionsTrendReasons');
if (conditionsTrendReasonsToggle && conditionsTrendReasonsPanel) {
    conditionsTrendReasonsToggle.addEventListener('click', () => {
        const willShow = conditionsTrendReasonsPanel.hidden;
        conditionsTrendReasonsPanel.hidden = !willShow;
        conditionsTrendReasonsToggle.setAttribute('aria-expanded', String(willShow));
        conditionsTrendReasonsToggle.setAttribute('aria-label', willShow ? 'Hide conditions trend reasons' : 'Show conditions trend reasons');
        conditionsTrendReasonsToggle.title = willShow ? 'Hide information' : 'More information';
        const label = document.getElementById('conditionsTrendReasonsButtonLabel');
        if (label) label.textContent = willShow ? 'Less information' : 'More information';
    });
}

function bindPersistentCompactToggle(toggleId, cardSelector, contentId, storageKey, sectionName) {
    const toggle = document.getElementById(toggleId);
    const card = toggle?.closest(cardSelector);
    const content = document.getElementById(contentId);
    if (!toggle || !card || !content) return;

    const applyState = compact => {
        card.classList.toggle('is-compact', compact);
        content.hidden = compact;
        toggle.innerHTML = compact
            ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg>'
            : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 10l5-5 5 5"/></svg>';
        toggle.setAttribute('aria-expanded', compact ? 'false' : 'true');
        toggle.setAttribute('aria-label', (compact ? 'Maximise ' : 'Minimise ') + sectionName);
        toggle.title = (compact ? 'Maximise ' : 'Minimise ') + sectionName;
    };

    let compact = false;
    try {
        compact = window.localStorage.getItem(storageKey) === 'true';
    } catch (error) {
        // Keep the control usable when browser storage is unavailable.
    }
    applyState(compact);

    toggle.addEventListener('click', () => {
        if (card.dataset.compactTransition === 'true') return;
        const wasCompact = compact;
        const viewportTop = toggle.getBoundingClientRect().top;
        compact = !compact;
        animateCompactCard(card, content, wasCompact, () => applyState(compact)).then(() => {
            if (wasCompact) {
                const cardTop = card.getBoundingClientRect().top;
                window.scrollTo({ top: window.scrollY + cardTop, behavior: 'instant' });
            } else {
                const adjustment = toggle.getBoundingClientRect().top - viewportTop;
                if (Math.abs(adjustment) > 0.5) window.scrollTo({ top: window.scrollY + adjustment, behavior: 'instant' });
            }
        });
        try {
            window.localStorage.setItem(storageKey, compact ? 'true' : 'false');
        } catch (error) {
            // The current-page state still works if persistence is blocked.
        }
    });
}

bindPersistentCompactToggle('wviCompactToggle', '.weather-change-card', 'wviCardContent', 'gaugeiq.wvi.minimized', 'Weather Volatility Index section');
bindPersistentCompactToggle('windCardCompactToggle', '.wind-gauge-card', 'windCardContent', 'gaugeiq.wind.minimized', 'wind telemetry');
bindPersistentCompactToggle('moonCompactToggle', '#moonHudCard', 'moonCardContent', 'gaugeiq.moon.minimized', 'moon card content');
bindPersistentCompactToggle('tideCompactToggle', '#tideHud', 'tideCardContent', 'gaugeiq.tide.minimized', 'tide card content');
bindPersistentCompactToggle('conditionsTrendCompactToggle', '.conditions-trend-card', 'conditionsTrendCardContent', 'gaugeiq.conditionsTrend.minimized', 'Conditions Trend content');

const historyToggle = document.getElementById('historyToggle');
const historyContent = document.getElementById('historyContent');
let historyHasLoaded = false;
if (historyToggle && historyContent) {
    historyToggle.addEventListener('click', () => {
        const willExpand = historyContent.hidden;
        historyContent.hidden = !willExpand;
        historyToggle.setAttribute('aria-expanded', String(willExpand));
        if (willExpand && !historyHasLoaded) {
            historyHasLoaded = true;
            loadHistory(24);
        }
    });
}

loadWeatherChange();

async function checkForGaugeIQUpdate() {
    const notice = document.getElementById('updateNotice');
    const title = document.getElementById('updateNoticeTitle');
    const message = document.getElementById('updateNoticeText');
    const link = document.getElementById('updateNoticeLink');
    if (!notice || !title || !message || !link) return;

    try {
        const response = await fetch('../api/update-check.php', { cache: 'no-store' });
        if (!response.ok) return;

        const data = await response.json();
        if (!data.update_available) return;

        title.textContent = 'GaugeIQ Update Available';
        message.textContent = 'Version ' + data.latest_version + ' is available.';
        link.href = data.release_url || '#';
        notice.hidden = false;
    } catch {
        // Update checks are optional and must never interrupt the dashboard.
    }
}

checkForGaugeIQUpdate();

const cronCopyButton = document.getElementById('cronCopyButton');
const cronCommand = document.getElementById('cronCommand');
const cronCopyStatus = document.getElementById('cronCopyStatus');
if (cronCopyButton && cronCommand) {
    cronCopyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(cronCommand.textContent.trim());
            cronCopyStatus.textContent = 'Command copied. Paste it into cPanel Cron Jobs.';
            cronCopyButton.textContent = 'Copied';
            setTimeout(() => { cronCopyButton.textContent = 'Copy command'; }, 1800);
        } catch {
            cronCopyStatus.textContent = 'Copy failed. Select the command and copy it manually.';
        }
    });
}


// Returning to the app does not trigger a weather refresh. The scheduled
// server monitor remains the sole source of new observations.


const deviceViewButton = document.getElementById('deviceViewButton');
const deviceList = document.getElementById('deviceList');

function formatDeviceDate(value) {
    if (!value) return 'Not recorded';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString('en-ZA', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Johannesburg' });
}

async function getCurrentPushEndpointHash() {
    try {
        if (!('PushManager' in window)) return null;
        const registration = await getRegistration();
        const subscription = await registration.pushManager.getSubscription();
        if (!subscription) return null;
        const bytes = new TextEncoder().encode(subscription.endpoint);
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        return [...new Uint8Array(digest)].map(b => b.toString(16).padStart(2, '0')).join('');
    } catch {
        return null;
    }
}

async function loadDeviceList() {
    deviceList.innerHTML = '<p class="muted">Loading devices…</p>';
    try {
        const response = await fetch('../api/push-devices.php', { cache: 'no-store' });
        if (!response.ok) throw new Error('Unable to load registered devices.');
        const data = await response.json();
        const currentHash = await getCurrentPushEndpointHash();
        const devices = Array.isArray(data.devices) ? data.devices : [];

        if (!devices.length) {
            deviceList.innerHTML = '<p class="muted">No registered notification devices.</p>';
            return;
        }

        deviceList.innerHTML = devices.map(device => {
            const current = currentHash && currentHash === device.endpoint_hash;
            const pushStatus = device.last_push_status === 'sent'
                ? 'Last notification accepted by push service'
                : device.last_push_status === 'failed'
                    ? 'Last notification failed: ' + (device.last_push_error || 'unknown error')
                    : 'No notification delivery attempt recorded yet';

            return '<div class="device-item">' +
                '<div class="device-item-heading"><strong>' + device.device + (current ? ' · This device' : '') + '</strong><button type="button" class="device-delete" data-device-id="' + device.id + '">Delete</button></div>' +
                '<div class="device-details"><span>Browser</span><strong>' + device.browser + '</strong><span>Registered</span><strong>' + formatDeviceDate(device.created_at) + '</strong><span>Last seen</span><strong>' + formatDeviceDate(device.last_seen_at || device.updated_at) + '</strong><span>Delivery</span><strong>' + pushStatus + '</strong></div>' +
                '</div>';
        }).join('');

        deviceList.querySelectorAll('.device-delete').forEach(button => {
            button.addEventListener('click', async () => {
                if (!window.confirm('Delete this notification device?')) return;
                try {
                    const csrf = document.querySelector('input[name="csrf"]')?.value || '';
                    const body = new URLSearchParams({ id: button.dataset.deviceId, csrf });
                    const response = await fetch('../api/push-devices.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
                    if (!response.ok) throw new Error('Unable to delete the device.');
                    await loadDeviceList();
                    status.textContent = 'Notification device removed.';
                } catch (error) {
                    status.textContent = error instanceof Error ? error.message : 'Unable to delete the device.';
                }
            });
        });
    } catch (error) {
        deviceList.innerHTML = '<p class="muted">' + (error instanceof Error ? error.message : 'Unable to load devices.') + '</p>';
    }
}

if (deviceViewButton && deviceList) {
    deviceViewButton.addEventListener('click', async () => {
        const open = deviceList.hidden;
        deviceList.hidden = !open;
        deviceViewButton.setAttribute('aria-expanded', open ? 'true' : 'false');
        deviceViewButton.textContent = open ? 'Hide' : 'View';
        if (open) await loadDeviceList();
    });
}


// Keep the existing header control as a simple button to the original page.
// Navigation is bound externally because the site's CSP blocks inline handlers.
(() => {
    const button = document.getElementById('gaugeiqMenuButton');
    if (!button) return;
    button.addEventListener('click', () => {
        window.location.href = 'login.php';
    });
})();


// Keep animated weather SVGs running when Safari pauses off-screen images or
// suspends the PWA in the background. A fragment gives each image a fresh SVG
// document instance without changing the requested file or its HTTP cache key.
(() => {
    const selector = 'img[src*="weather-icons/"]';
    const images = [...document.querySelectorAll(selector)];
    if (!images.length) return;

    function sourceFor(image) {
        if (!image.dataset.weatherIconSource) {
            // Keep the original URL so each resume can force a fresh SVG document.
            image.dataset.weatherIconSource = (image.getAttribute('src') || '').split('#')[0].replace(/([?&])_gqanim=\d+/, '');
        }
        return image.dataset.weatherIconSource;
    }

    function restartAnimation(image) {
        const source = sourceFor(image);
        if (!source || image.hidden) return;
        // Safari can leave an off-screen SVG's SMIL timeline suspended. A unique
        // query value forces a new image document when it returns to the viewport.
        const separator = source.includes('?') ? '&' : '?';
        image.setAttribute('src', source + separator + '_gqanim=' + Date.now());
    }

    function isInViewport(image) {
        const rect = image.getBoundingClientRect();
        return rect.bottom > 0 && rect.right > 0
            && rect.top < window.innerHeight && rect.left < window.innerWidth;
    }

    // Preserve the emoji fallback on the main temperature card.
    images.forEach(image => {
        const fallback = image.parentElement?.querySelector('.temperature-forecast-fallback');
        if (fallback) {
            const showFallback = () => {
                image.hidden = true;
                fallback.hidden = false;
            };
            image.addEventListener('error', showFallback, { once: true });
            if (image.complete && image.naturalWidth === 0) showFallback();
        }
    });

    if ('IntersectionObserver' in window) {
        const visibility = new WeakMap();
        const observer = new IntersectionObserver(entries => {
            entries.forEach(entry => {
                const wasVisible = visibility.get(entry.target);
                const visible = entry.isIntersecting;
                visibility.set(entry.target, visible);
                if (visible && wasVisible === false) restartAnimation(entry.target);
            });
        }, { threshold: 0.01 });
        images.forEach(image => observer.observe(image));
    }

    function resumeVisibleAnimations() {
        images.forEach(image => {
            if (isInViewport(image)) restartAnimation(image);
        });
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') resumeVisibleAnimations();
    });
    window.addEventListener('pageshow', resumeVisibleAnimations);
})();


// Measure device-to-server upload, server-to-device download, and round-trip latency.
// Tests are transient and use same-origin endpoints; no results are stored.
function formatNetworkSpeed(bitsPerSecond) {
    const units = [[1_000_000_000, 'Gb/s'], [1_000_000, 'Mb/s'], [1_000, 'kb/s'], [1, 'b/s']];
    const [divisor, unit] = units.find(([threshold]) => bitsPerSecond >= threshold) || units[3];
    const speed = bitsPerSecond / divisor;
    return speed.toLocaleString(undefined, {
        minimumFractionDigits: 0,
        maximumFractionDigits: speed >= 100 ? 0 : speed >= 10 ? 1 : 2
    }) + ' ' + unit;
}

async function updateNetworkDiagnostics() {
    const uploadOutput = document.getElementById('networkUplinkStatus');
    const downloadOutput = document.getElementById('networkDownlinkStatus');
    const pingOutput = document.getElementById('networkPingStatus');
    if (!uploadOutput && !downloadOutput && !pingOutput) return;

    const testRequest = async (url, options = {}, consumeResponse = response => response) => {
        const controller = new AbortController();
        const timeoutId = window.setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin', ...options, signal: controller.signal });
            // Keep the timeout active while the response body is being read too.
            return await consumeResponse(response);
        } finally {
            window.clearTimeout(timeoutId);
        }
    };

    if (uploadOutput) {
        try {
            const payload = new Uint8Array(32 * 1024);
            const startedAt = performance.now();
            const response = await testRequest('network-speed-test.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/octet-stream' },
                body: payload
            });
            if (!response.ok) throw new Error('Upload test failed');
            const elapsed = (performance.now() - startedAt) / 1000;
            if (elapsed <= 0) throw new Error('Invalid timing');
            uploadOutput.textContent = 'Upload speed: ~' + formatNetworkSpeed(payload.byteLength * 8 / elapsed);
            uploadOutput.dataset.state = 'measured';
        } catch {
            uploadOutput.textContent = 'Upload speed: unavailable';
            uploadOutput.dataset.state = 'error';
        }
    }

    if (downloadOutput) {
        try {
            const startedAt = performance.now();
            const data = await testRequest('network-download-test.php', {}, async response => {
                if (!response.ok) throw new Error('Download test failed');
                return await response.arrayBuffer();
            });
            const elapsed = (performance.now() - startedAt) / 1000;
            if (elapsed <= 0 || data.byteLength === 0) throw new Error('Invalid download timing');
            downloadOutput.textContent = 'Download speed: ~' + formatNetworkSpeed(data.byteLength * 8 / elapsed);
            downloadOutput.dataset.state = 'measured';
        } catch {
            downloadOutput.textContent = 'Download speed: unavailable';
            downloadOutput.dataset.state = 'error';
        }
    }

    if (pingOutput) {
        try {
            const startedAt = performance.now();
            const response = await testRequest('network-ping-test.php');
            if (!response.ok) throw new Error('Ping test failed');
            const milliseconds = performance.now() - startedAt;
            pingOutput.textContent = 'Ping to weather server: ' + milliseconds.toFixed(0) + ' ms';
            pingOutput.dataset.state = 'measured';
        } catch {
            pingOutput.textContent = 'Ping to weather server: unavailable';
            pingOutput.dataset.state = 'error';
        }
    }
}

updateNetworkDiagnostics();


// The primary Rain Radar renders GaugeIQ's time-matched ECMWF + projected H60B forecast agreement.
(() => {
    const dataNode = document.getElementById('rainfallRadarScanData');
    const echoes = document.getElementById('rainfallRadarEchoes');
    const scanButton = document.getElementById('rainfallRadarScanButton');
    const rangeButton = document.getElementById('rainfallRadarRangeButton');
    if (!dataNode || !echoes || !scanButton || !rangeButton) return;

    let scans;
    try { scans = JSON.parse(dataNode.textContent || '{}'); } catch { return; }
    const ranges = [50];
    let rangeIndex = 0;
    let scanMode = 'current';
    const radarCard = document.querySelector('.rainfall-radar-card');
    const radarCompactToggle = document.getElementById('radarCompactToggle');
    if (radarCard && radarCompactToggle) {
        const syncRadarCompactToggle = () => {
            const compact = radarCard.classList.contains('is-compact');
            radarCompactToggle.setAttribute('aria-expanded', compact ? 'false' : 'true');
            radarCompactToggle.innerHTML = compact
                ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg>'
                : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 10l5-5 5 5"/></svg>';
            radarCompactToggle.setAttribute('aria-label', (compact ? 'Maximise ' : 'Minimise ') + 'rainfall radar');
            radarCompactToggle.title = (compact ? 'Maximise ' : 'Minimise ') + 'rainfall radar';
            syncRadarMotion();
        };
        radarCompactToggle.addEventListener('click', () => {
            const wasCompact = radarCard.classList.contains('is-compact');
            const viewportTop = radarCompactToggle.getBoundingClientRect().top;
            const radarContent = document.getElementById('rainfallRadarContent');
            animateCompactCard(radarCard, radarContent, wasCompact, () => {
                radarCard.classList.toggle('is-compact');
                syncRadarCompactToggle();
            }).then(() => {
                if (wasCompact) {
                    const cardTop = radarCard.getBoundingClientRect().top;
                    window.scrollTo({ top: window.scrollY + cardTop, behavior: 'instant' });
                } else {
                    const adjustment = radarCompactToggle.getBoundingClientRect().top - viewportTop;
                    if (Math.abs(adjustment) > 0.5) window.scrollTo({ top: window.scrollY + adjustment, behavior: 'instant' });
                }
            });
        });
        syncRadarCompactToggle();
    }
    const svgNs = 'http://www.w3.org/2000/svg';
    const byId = id => document.getElementById(id);
    const getSweepElapsedSeconds = () => {
        const sweep = document.querySelector('.rainfall-radar-sweep');
        const animation = sweep?.getAnimations().find(item => item.playState !== 'idle');
        const currentTime = Number(animation?.currentTime);
        const period = Number(window.gaugeIQRadarSweepPeriodSeconds) || 9;
        return Number.isFinite(currentTime) ? ((currentTime / 1000) % period + period) % period : 0;
    };
    const echoDelayForBearing = bearing => {
        const period = Number(window.gaugeIQRadarSweepPeriodSeconds) || 9;
        const untilSweep = ((((Number(bearing) - 59) % 360) + 360) % 360) / 360 * period;
        const elapsedSincePass = (getSweepElapsedSeconds() - untilSweep + period) % period;
        return -elapsedSincePass;
    };
    // The echo layer is north-up unless compass mode is active. Keep this
    // shared heading available to scans rendered after compass activation.
    window.gaugeIQRadarCompassHeading = 0;
    window.gaugeIQRadarEchoDelay = echoDelayForBearing;
    const displayTime = value => {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleTimeString('en-ZA', {hour:'2-digit',minute:'2-digit',timeZone:'Africa/Johannesburg'});
    };

    function renderCells(frame) {
        const range = ranges[rangeIndex];
        const cells = Array.isArray(frame?.rain_cells) ? frame.rain_cells : [];
        let visibleCount = 0;
        echoes.replaceChildren();
        cells.forEach(cell => {
            const distance = Number(cell.distance_km);
            const bearing = Number(cell.bearing_degrees);
            const intensity = String(cell.intensity || '');
            const intensityRank = ({light:1, moderate:2, heavy:3, very_heavy:4, extreme:5})[intensity] || 0;
            if (!Number.isFinite(distance) || !Number.isFinite(bearing) || intensityRank === 0 || distance > range) return;
            const ratio = Math.max(0, Math.min(1, distance / range));
            const radians = bearing * Math.PI / 180;
            const spot = document.createElementNS(svgNs, 'circle');
            const radius = 4 + intensityRank * 0.9;
            // The marker is an observed categorical H60B footprint, not a synthetic rate.
            const phase = echoDelayForBearing(bearing);
            spot.setAttribute('class', 'rainfall-radar-cell rainfall-radar-grid-cell');
            spot.setAttribute('data-bearing', bearing.toFixed(2));
            spot.setAttribute('data-distance', distance.toFixed(1));
            spot.setAttribute('data-intensity', intensity);
            spot.setAttribute('cx', (160 + Math.sin(radians) * 136 * ratio).toFixed(2));
            spot.setAttribute('cy', (160 - Math.cos(radians) * 136 * ratio).toFixed(2));
            spot.setAttribute('r', radius.toFixed(2));
            spot.setAttribute('fill', ({light:'#00E5FF', moderate:'#A6FF00', heavy:'#FF8C00', very_heavy:'#FFD000', extreme:'#FF3030'})[intensity]);
            spot.setAttribute('fill-opacity', '0.82');
            spot.setAttribute('filter', 'url(#rainfallRadarGlow)');
            spot.style.animationDelay = phase.toFixed(3) + 's';
            const title = document.createElementNS(svgNs, 'title');
            title.textContent = intensity.replace('_', ' ') + (scans.mode === 'forecast' ? ' agreed forecast footprint at ' : ' H60B footprint at ') + distance.toFixed(1) + ' km';
            spot.appendChild(title);
            echoes.appendChild(spot);
            visibleCount++;
        });
        const empty = byId('rainfallRadarEmpty');
        if (empty) {
            const nearestWetValue = frame?.nearest_wet_distance_km ?? frame?.nearest_rain_km;
        const nearestWet = nearestWetValue === null || nearestWetValue === undefined || nearestWetValue === '' ? NaN : Number(nearestWetValue);
            const wetCount = Number(frame?.wet_pixels_within_600km || 0);
            const scanName = scanMode === 'current' ? 'latest' : 'previous';
            const forecastEmptyMessage = scans.status === 'insufficient_h60b_motion'
                ? 'Not enough reliable H60B movement observations to project a forecast footprint.'
                : (scans.status === 'h60b_observation_stale'
                    ? 'The latest H60B observation is too old to project safely.'
                    : 'No same-time spatial overlap in this forecast frame.');
            empty.textContent = scans.mode === 'forecast'
                ? (visibleCount === 0 ? forecastEmptyMessage : '')
                : (Number.isFinite(nearestWet) && nearestWet > range
                    ? 'Nearest classified precipitation is ' + Math.round(nearestWet) + ' km away, outside the ' + range + ' km radar display range.'
                    : (wetCount === 0 ? 'No classified H60B precipitation detected within 600 km in the ' + scanName + ' observation.' : 'No classified H60B precipitation footprint within the ' + range + ' km radar display range in the ' + scanName + ' observation.'));
            empty.hidden = visibleCount > 0;
        }
    }

    function updateRange() {
        const range = ranges[rangeIndex];
        rangeButton.textContent = range + ' KM';
        rangeButton.dataset.rangeKm = String(range);
        document.querySelectorAll('.rainfall-radar-range-label').forEach(label => {
            const kilometres = Number(label.dataset.ringKm);
            label.textContent = kilometres.toLocaleString(undefined, {maximumFractionDigits:1}) + ' km';
        });
        rangeButton.textContent = '50 KM';
        rangeButton.disabled = true;
    }

    function updateScan() {
        const frame = scans[scanMode];
        const current = scanMode === 'current';
        const forecastMode = scans.mode === 'forecast';
        scanButton.textContent = forecastMode ? (current ? 'FIRST FORECAST' : 'NEXT FORECAST') : (current ? 'LATEST OBSERVATION' : 'PREVIOUS OBSERVATION');
        scanButton.dataset.scanMode = scanMode;
        scanButton.classList.toggle('is-active', current);
        scanButton.setAttribute('aria-pressed', current ? 'true' : 'false');
        const time = displayTime(frame?.time);
        // H60B reports the nearest classified wet pixel across its 600 km
        // search radius separately from the 50 km radar display footprint.
        // Prefer the wider-range summary so JavaScript does not erase the
        // useful PHP readout whenever the nearest rain is outside the scope.
        const intensity = String(frame?.nearest_wet_intensity || frame?.nearest_rain_intensity || '');
        byId('rainfallRadarLocalAmount').textContent = intensity ? intensity.replace('_', ' ').toUpperCase() : '—';
        const nearestValue = frame?.nearest_wet_distance_km ?? frame?.nearest_rain_km;
        const nearest = nearestValue === null || nearestValue === undefined || nearestValue === '' ? NaN : Number(nearestValue);
        byId('rainfallRadarNearestDistance').textContent =
            Number.isFinite(nearest) ? Math.round(nearest) + ' km' : '—';
        const h60bRateValue = frame?.nearest_rain_precipitation_mm_per_hour ?? frame?.rain_cells?.[0]?.h60b_rainfall_mm_per_hour ?? frame?.rain_cells?.[0]?.rainfall_mm_per_hour;
        const ecmwfRateValue = frame?.rain_cells?.[0]?.ecmwf_precipitation_mm_per_hour;
        const h60bRate = h60bRateValue === null || h60bRateValue === undefined ? NaN : Number(h60bRateValue);
        const ecmwfRate = ecmwfRateValue === null || ecmwfRateValue === undefined ? NaN : Number(ecmwfRateValue);
        byId('rainfallRadarNearestAmount').textContent = forecastMode
            ? (Number.isFinite(h60bRate) && Number.isFinite(ecmwfRate)
                ? 'H60B ' + h60bRate.toFixed(2) + ' mm/h · ECMWF ' + ecmwfRate.toFixed(2) + ' mm/h'
                : 'No agreed wet footprint')
            : (Number.isFinite(nearest) && nearest > 50 ? 'outside 50 km display range' : (intensity ? intensity.replace('_', ' ') + ' observed footprint' : 'No wet footprint detected'));
        byId('rainfallRadarTrendLabel').textContent = forecastMode ? 'PROJECTED RAIN MOVEMENT' : 'RAIN MOVEMENT';
        const motion = scans.motion || {};
        const closingSpeed = Number(motion.closing_speed_kmh);
        let movementValue = forecastMode ? 'Insufficient H60B movement data' : 'Insufficient observations';
        if (forecastMode && scans.status !== 'agreement') {
            movementValue = scans.status === 'h60b_observation_stale'
                ? 'H60B observation stale'
                : (scans.status === 'insufficient_h60b_motion' ? 'Insufficient H60B movement data' : 'No agreed rain footprint');
        } else if (motion.status === 'approaching' && Number.isFinite(Number(motion.arrival_minutes))) {
            movementValue = 'Approaching · ETA ' + Math.round(Number(motion.arrival_minutes)) + ' min';
        } else if (motion.status === 'no_current_wet_footprint') {
            movementValue = 'No active wet footprint';
        } else if (['medium', 'high'].includes(String(motion.confidence || 'low')) && Number(motion.observations) >= 3 && Number.isFinite(closingSpeed) && closingSpeed >= 5) {
            movementValue = 'Moving closer';
        } else if (['medium', 'high'].includes(String(motion.confidence || 'low')) && Number(motion.observations) >= 3 && Number.isFinite(closingSpeed) && closingSpeed <= -5) {
            movementValue = 'Moving away';
        } else if (['medium', 'high'].includes(String(motion.confidence || 'low')) && Number(motion.observations) >= 3 && motion.status === 'stationary_or_unresolved') {
            movementValue = 'Stationary / unresolved';
        } else if (['medium', 'high'].includes(String(motion.confidence || 'low')) && Number(motion.observations) >= 3 && motion.status === 'movement_detected') {
            movementValue = 'Movement detected';
        }
        const movementElement = byId('rainfallRadarTrendValue');
        movementElement.textContent = movementValue;
        movementElement.title = (forecastMode ? 'H60B projected motion · ' : 'Observed footprint tracking · ') + (motion.observations || 0) + ' observations · ' + (motion.confidence || 'low') + ' confidence';
        movementElement.setAttribute('aria-label', movementValue);
        const confidenceElement = byId('rainfallRadarConfidence');
        if (confidenceElement) {
            confidenceElement.textContent = (forecastMode ? 'H60B TRACK · ' : 'OBSERVED TRACK · ')
                + String(motion.confidence || 'low').toUpperCase() + ' CONFIDENCE · '
                + Number(motion.observations || 0) + ' OBSERVATIONS';
        }
        document.querySelectorAll('.rainfall-radar-timeline,.rainfall-radar-consistency').forEach(el => {
            el.hidden = true;
        });
        renderCells(frame);
    }

    scanButton.disabled = !scans.current || !scans.previous;
    if (!scans.current) scanButton.title = scans.mode === 'forecast' ? 'Waiting for a combined forecast frame.' : 'Waiting for a complete H60B observation set.';
    else if (!scans.previous) scanButton.title = scans.mode === 'forecast' ? 'Only one combined forecast frame is currently available.' : 'A previous H60B observation is not available yet.';
    scanButton.addEventListener('click', () => {
        if (!scans.previous) return;
        scanMode = scanMode === 'current' ? 'previous' : 'current';
        updateScan();
    });
    // The radar feed and display are intentionally limited to a 50 km radius.
    updateRange();
    updateScan();

    function syncRadarMotion() {
        const paused = document.visibilityState !== 'visible' || radarCard?.classList.contains('is-compact');
        document.querySelectorAll('.rainfall-radar-sweep, .rainfall-radar-cell').forEach(element => {
            element.getAnimations().forEach(animation => {
                if (paused) animation.pause();
                else animation.play();
            });
        });
    }
    document.addEventListener('visibilitychange', syncRadarMotion);
    if (radarCard && typeof MutationObserver !== 'undefined') {
        new MutationObserver(syncRadarMotion).observe(radarCard, {attributes:true, attributeFilter:['class']});
    }
    syncRadarMotion();
})();


// Rainfall radar compass: rotate the echoes and animated sweep together.
// The radar housing, range rings and labels remain fixed.
(() => {
    const radarEchoes = document.getElementById('rainfallRadarEchoes');
    const radarCompassLayer = document.getElementById('rainfallRadarCompassLayer');
    const radarCompassButton = document.getElementById('rainfallRadarCompassButton');
    const radarCompassStatus = document.getElementById('rainfallRadarCompassStatus');
    if (!radarEchoes || !radarCompassLayer || !radarCompassButton) return;

    const storageKey = 'gaugeiq-rain-radar-compass-enabled-v1';
    const permissionStorageKey = 'gaugeiq-compass-permission-granted-v1';
    const legacyPermissionStorageKey = 'gaugeiq-rain-radar-compass-permission-granted-v1';
    const permissionApi = typeof DeviceOrientationEvent !== 'undefined'
        && typeof DeviceOrientationEvent.requestPermission === 'function';
    let permissionPreviouslyGranted = false;
    let enabled = windCompassEnabled;
    try {
        permissionPreviouslyGranted = localStorage.getItem(permissionStorageKey) === 'true'
            || localStorage.getItem(legacyPermissionStorageKey) === 'true';
        if (permissionPreviouslyGranted) {
            localStorage.setItem(permissionStorageKey, 'true');
        }
        enabled = windCompassEnabled;
    } catch {}
    let listening = false;
    let nativeHeadingSeen = false;
    let currentHeading = null;
    let targetHeading = null;
    let animationFrame = null;

    const normalize = value => {
        const number = Number(value);
        return Number.isFinite(number) ? ((number % 360) + 360) % 360 : null;
    };
    const deltaBetween = (from, to) => ((to - from + 540) % 360) - 180;
    const direction = degrees => ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][Math.round(degrees / 45) % 8];

    function setStatus(value) {
        if (radarCompassStatus) radarCompassStatus.textContent = value;
    }

    function renderHeading() {
        if (!enabled || currentHeading === null || targetHeading === null) {
            animationFrame = null;
            return;
        }
        const delta = deltaBetween(currentHeading, targetHeading);
        currentHeading = normalize(currentHeading + delta * 0.2);
        if (Math.abs(delta) < 0.08) currentHeading = targetHeading;

        // Rotate the echoes and sweep together so the sweep still passes
        // over each echo at the same point in its shared 9-second cycle.
        radarCompassLayer.setAttribute('transform', 'rotate(' + (-currentHeading).toFixed(2) + ' 160 160)');
        // Compass rotation is independent of the echo animation clock.
        // Never rewrite animation delays as the device heading changes.
        setStatus('Heading ' + Math.round(currentHeading) + '° · ' + direction(currentHeading));

        if (Math.abs(deltaBetween(currentHeading, targetHeading)) < 0.08) {
            currentHeading = targetHeading;
            window.gaugeIQRadarCompassHeading = currentHeading;
            animationFrame = null;
            return;
        }
        animationFrame = requestAnimationFrame(renderHeading);
    }

    function applyHeading(value) {
        const heading = normalize(value);
        if (!enabled || heading === null) return;
        targetHeading = heading;
        if (currentHeading === null) currentHeading = heading;
        if (animationFrame === null) animationFrame = requestAnimationFrame(renderHeading);
    }

    function handleOrientation(event) {
        if (!enabled) return;
        let heading = null;
        if (Number.isFinite(event.webkitCompassHeading)) {
            nativeHeadingSeen = true;
            heading = event.webkitCompassHeading;
        } else if (!nativeHeadingSeen && event.absolute === true && Number.isFinite(event.alpha)) {
            const screenAngle = Number(window.screen?.orientation?.angle ?? window.orientation ?? 0);
            heading = 360 - event.alpha + (Number.isFinite(screenAngle) ? screenAngle : 0);
        }
        if (heading !== null) applyHeading(heading);
    }

    function startListening() {
        if (listening) return;
        window.addEventListener('deviceorientation', handleOrientation, true);
        window.addEventListener('deviceorientationabsolute', handleOrientation, true);
        listening = true;
    }

    function updateButton() {
        radarCompassButton.textContent = enabled ? 'Disable Compass' : 'Enable Compass';
        radarCompassButton.setAttribute('aria-pressed', enabled ? 'true' : 'false');
        radarCompassButton.classList.toggle('is-enabled', enabled);
        radarCompassButton.disabled = !('DeviceOrientationEvent' in window);
    }

    async function enableCompass() {
        if (!('DeviceOrientationEvent' in window)) {
            setStatus('Compass unavailable');
            updateButton();
            return;
        }
        try {
            if (typeof DeviceOrientationEvent.requestPermission === 'function'
                && localStorage.getItem(permissionStorageKey) !== 'true') {
                // The shared Wind switch requests iOS permission once. Radar
                // then reuses that grant and joins the same sensor session.
                const permission = await DeviceOrientationEvent.requestPermission();
                if (permission !== 'granted') throw new Error('Compass permission was not granted.');
                try {
                    localStorage.setItem(permissionStorageKey, 'true');
                    localStorage.setItem(legacyPermissionStorageKey, 'true');
                    permissionPreviouslyGranted = true;
                } catch {
                    // Permission remains valid for this session if storage is unavailable.
                }
            }
            enabled = true;
            try { localStorage.setItem(storageKey, 'true'); } catch {}
            nativeHeadingSeen = false;
            currentHeading = null;
            targetHeading = null;
            startListening();
            setStatus('Finding heading…');
            updateButton();
        } catch (error) {
            setStatus(error instanceof Error ? error.message : 'Compass unavailable');
            updateButton();
        }
    }

    function disableCompass() {
        enabled = false;
        try { localStorage.setItem(storageKey, 'false'); } catch {}
        if (listening) {
            window.removeEventListener('deviceorientation', handleOrientation, true);
            window.removeEventListener('deviceorientationabsolute', handleOrientation, true);
            listening = false;
        }
        if (animationFrame !== null) cancelAnimationFrame(animationFrame);
        animationFrame = null;
        nativeHeadingSeen = false;
        currentHeading = null;
        targetHeading = null;
        radarCompassLayer.setAttribute('transform', 'rotate(0 160 160)');
        // Reset map orientation without touching the shared echo animation clock.
        window.gaugeIQRadarCompassHeading = 0;
        setStatus('North-up');
        updateButton();
    }

    window.addEventListener('gaugeiq-compass-enable', () => {
        if (!enabled) enableCompass();
    });
    window.addEventListener('gaugeiq-compass-disable', () => {
        if (enabled) disableCompass();
    });

    if (enabled) {
        startListening();
        setStatus('Finding heading…');
    } else {
        setStatus('North-up');
    }
    updateButton();
})();

// Satellite layer guide uses the same compact footer control as the other dashboard cards.
(() => {
    const card = document.querySelector('.weather-map-layer-guide-card');
    const toggle = document.getElementById('weatherMapLayersToggle');
    if (!card || !toggle) return;
    const storageKey = 'gaugeiq.weatherMapLayers.minimized';
    try {
        card.classList.toggle('is-compact', window.localStorage.getItem(storageKey) === 'true');
    } catch (error) {
        // Keep the control usable when browser storage is unavailable.
    }
    const sync = () => {
        const compact = card.classList.contains('is-compact');
        toggle.setAttribute('aria-expanded', compact ? 'false' : 'true');
        toggle.innerHTML = compact
            ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg>'
            : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 10l5-5 5 5"/></svg>';
        toggle.setAttribute('aria-label', (compact ? 'Maximise ' : 'Minimise ') + 'Understanding the Layers');
        toggle.title = (compact ? 'Maximise ' : 'Minimise ') + 'Understanding the Layers';
    };
    toggle.addEventListener('click', () => {
        card.classList.toggle('is-compact');
        sync();
        try {
            window.localStorage.setItem(storageKey, card.classList.contains('is-compact') ? 'true' : 'false');
        } catch (error) {
            // The minimizer remains functional for this page view.
        }
    });
    sync();
})();
