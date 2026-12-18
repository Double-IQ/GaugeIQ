// Compass/location permission status for the top telemetry card.
// Request once as soon as GaugeIQ starts; the compass instrument remains grey
// until the browser grants geolocation permission. Tapping it retries the request.
(() => {
    const indicator = document.getElementById('topCompassStatus');
    if (!indicator) return;

    let requesting = false;

    function setStatus(granted, message) {
        indicator.classList.toggle('is-on', granted);
        indicator.classList.toggle('is-off', !granted);
        indicator.classList.remove('is-error');
        indicator.setAttribute('aria-label', granted ? 'Location access enabled' : 'Location access not enabled');
        indicator.title = message;
    }

    function requestLocation() {
        if (requesting) return;
        if (!navigator.geolocation) {
            setStatus(false, 'Location is not available in this browser or context.');
            return;
        }

        requesting = true;
        indicator.setAttribute('aria-label', 'Requesting location access');
        indicator.title = 'Requesting location access…';
        navigator.geolocation.getCurrentPosition(
            () => {
                requesting = false;
                setStatus(true, 'Location access enabled');
                window.dispatchEvent(new CustomEvent('gaugeiq:location-permission-granted'));
            },
            error => {
                requesting = false;
                const message = error.code === error.PERMISSION_DENIED
                    ? 'Location access is blocked. Enable it in your browser or device settings, then tap here to retry.'
                    : error.code === error.POSITION_UNAVAILABLE
                        ? 'Your device could not determine its location. Tap to try again.'
                        : 'Location request timed out. Tap to try again.';
                setStatus(false, message);
            },
            { enableHighAccuracy: false, timeout: 12000, maximumAge: 300000 }
        );
    }

    indicator.addEventListener('click', requestLocation);

    if (navigator.permissions?.query) {
        navigator.permissions.query({ name: 'geolocation' }).then(permission => {
            const syncPermission = () => {
                if (permission.state === 'granted') setStatus(true, 'Location access enabled');
                else setStatus(false, permission.state === 'denied'
                    ? 'Location access is blocked. Enable it in your browser or device settings, then tap here to retry.'
                    : 'Tap to allow GaugeIQ to access your location.');
            };
            syncPermission();
            permission.addEventListener?.('change', syncPermission);
        }).catch(() => {});
    }

    // Trigger the browser's permission prompt immediately on app startup.
    requestLocation();
})();
