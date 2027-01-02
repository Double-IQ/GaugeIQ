const metric = document.getElementById('metric');
const condition = document.getElementById('condition_type');
const valueField = document.getElementById('valueField');
const valueInput = document.getElementById('value');
const degreesField = document.getElementById('degreesField');
const speedField = document.getElementById('speedField');
const fromField = document.getElementById('fromField');

function refreshFields() {
    const m = metric.value;
    const c = condition.value;
    const direction = m === 'wind_direction' && c === 'specific';
    const combined = m === 'wind' && c === 'speed_and_direction';
    const weatherVolatility = m === 'weather_stability';

    degreesField.hidden = !direction;
    valueField.hidden = direction || combined;
    speedField.hidden = !combined;
    fromField.hidden = !combined;

    if (valueInput) {
        if (weatherVolatility) {
            valueInput.min = '0';
            valueInput.max = '10';
            valueInput.step = '0.1';
        } else if (m === 'dew_point') {
            valueInput.min = '-100';
            valueInput.max = '60';
            valueInput.step = '0.1';
        } else if (m === 'humidity') {
            valueInput.min = '0';
            valueInput.max = '100';
            valueInput.step = '1';
        } else if (m === 'wind_speed') {
            valueInput.min = '0';
            valueInput.max = '500';
            valueInput.step = '0.1';
        } else {
            valueInput.min = '0';
            valueInput.removeAttribute('max');
            valueInput.step = '0.1';
        }
    }

    if (weatherVolatility) {
        condition.value = 'above';
        valueField.hidden = false;
        const aboveOption = [...condition.options].find(option => option.value === 'above');
        if (aboveOption) aboveOption.textContent = 'Rises to or above';
        const help = document.getElementById('weatherVolatilityHelp');
        if (help) help.hidden = false;
    } else {
        const aboveOption = [...condition.options].find(option => option.value === 'above');
        if (aboveOption) aboveOption.textContent = 'Rises above';
        const help = document.getElementById('weatherVolatilityHelp');
        if (help) help.hidden = true;
    }

    [...condition.options].forEach(option => {
        option.hidden =
            m === 'weather_stability'
                ? option.value !== 'above'
                : m === 'wind_direction'
                    ? !['change', 'specific'].includes(option.value)
                    : m === 'wind'
                        ? option.value !== 'speed_and_direction'
                        : m === 'pressure'
                            ? ['specific', 'speed_and_direction'].includes(option.value)
                            : ['drop', 'specific', 'speed_and_direction'].includes(option.value);
    });

    if (m === 'wind') {
        condition.value = 'speed_and_direction';
    } else if (m === 'weather_stability') {
        condition.value = 'above';
    } else if (m === 'wind_direction' && !['change', 'specific'].includes(condition.value)) {
        condition.value = 'change';
    } else if (m !== 'wind_direction' && ['specific', 'speed_and_direction'].includes(condition.value)) {
        condition.value = 'change';
    }
}

// This script is also loaded on pages without the alert-creation form.
// Only initialise the creation-form controls when their fields are present.
if (metric && condition && valueField && degreesField && speedField && fromField) {
    metric.addEventListener('change', refreshFields);
    condition.addEventListener('change', refreshFields);
    refreshFields();
}


const compassChoices = document.querySelectorAll('.compass-choice');
const degreesInput = document.getElementById('degrees');

function refreshCompass() {
    if (!degreesInput) return;
    compassChoices.forEach(button => {
        button.classList.toggle('selected', button.dataset.degrees === degreesInput.value);
    });
}

if (degreesInput) {
    compassChoices.forEach(button => {
        button.addEventListener('click', () => {
            degreesInput.value = button.dataset.degrees;
            refreshCompass();
        });
    });
    refreshCompass();
}


function setupAlertEditing() {
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-edit-alert]');
        if (!button) return;
        const card = button.closest('[data-alert-card]');
        const form = card?.querySelector('[data-edit-form]');
        if (!card || !form) return;
        event.preventDefault();
        form.hidden = false;
        button.hidden = true;
        card.classList.add('editing');
    });

    document.addEventListener('click', event => {
        const button = event.target.closest('[data-cancel-edit]');
        if (!button) return;
        const card = button.closest('[data-alert-card]');
        const form = card?.querySelector('[data-edit-form]');
        const editButton = card?.querySelector('[data-edit-alert]');
        if (!card || !form || !editButton) return;
        event.preventDefault();
        form.hidden = true;
        editButton.hidden = false;
        card.classList.remove('editing');
    });

    document.querySelectorAll('[data-edit-form]').forEach(form => {
        const metric = form.querySelector('[data-edit-metric]');
        const condition = form.querySelector('[data-edit-condition]');
        const valueField = form.querySelector('[data-edit-value-field]');
        const valueInput = form.querySelector('input[name="value"]');
        const degreesField = form.querySelector('[data-edit-degrees-field]');
        const speedField = form.querySelector('[data-edit-speed-field]');
        const fromField = form.querySelector('[data-edit-from-field]');
        const toField = form.querySelector('[data-edit-to-field]');
        if (!metric || !condition) return;

        const refresh = () => {
            const isWind = metric.value === 'wind';
            const isDirection = metric.value === 'wind_direction';
            const isWeatherStability = metric.value === 'weather_stability';
            const combined = isWind && condition.value === 'speed_and_direction';

            degreesField.hidden = !(isDirection && condition.value === 'specific');
            valueField.hidden = isDirection || combined;
            speedField.hidden = !combined;
            fromField.hidden = !combined;

            if (valueInput) {
                if (isWeatherStability) {
                    valueInput.min = '0';
                    valueInput.max = '10';
                    valueInput.step = '0.1';
                } else if (metric.value === 'dew_point') {
                    valueInput.min = '-100';
                    valueInput.max = '60';
                    valueInput.step = '0.1';
                } else if (metric.value === 'humidity') {
                    valueInput.min = '0';
                    valueInput.max = '100';
                    valueInput.step = '1';
                } else if (metric.value === 'wind_speed') {
                    valueInput.min = '0';
                    valueInput.max = '500';
                    valueInput.step = '0.1';
                } else {
                    valueInput.min = '0';
                    valueInput.removeAttribute('max');
                    valueInput.step = '0.1';
                }
            }

            if (isWeatherStability) {
                condition.value = 'above';
                valueField.hidden = false;
                const aboveOption = [...condition.options].find(option => option.value === 'above');
                if (aboveOption) aboveOption.textContent = 'Rises to or above';
            } else {
                const aboveOption = [...condition.options].find(option => option.value === 'above');
                if (aboveOption) aboveOption.textContent = 'Rises above';
            }
            toField.hidden = !combined;

            [...condition.options].forEach(option => {
                option.hidden = isWeatherStability
                    ? option.value !== 'above'
                    : isDirection
                        ? !['change', 'specific'].includes(option.value)
                        : isWind
                            ? option.value !== 'speed_and_direction'
                            : metric.value === 'pressure'
                                ? ['specific', 'speed_and_direction'].includes(option.value)
                                : ['drop', 'specific', 'speed_and_direction'].includes(option.value);
            });

            if (isWeatherStability) {
                condition.value = 'above';
            } else if (isWind) {
                condition.value = 'speed_and_direction';
            } else if (isDirection && !['change', 'specific'].includes(condition.value)) {
                condition.value = 'change';
            } else if (!isDirection && ['specific', 'speed_and_direction'].includes(condition.value)) {
                condition.value = 'change';
            }
        };

        metric.addEventListener('change', refresh);
        condition.addEventListener('change', refresh);
        refresh();
    });
}

setupAlertEditing();


// Register or repair this browser's Web Push subscription from the Alerts page.
// The action is user-initiated so browsers can safely request notification permission.
(() => {
    const button = document.getElementById('enablePushNotificationsButton');
    const status = document.getElementById('pushNotificationSetupStatus');
    if (!button || !status) return;

    const decodeVapidKey = value => {
        const padding = '='.repeat((4 - value.length % 4) % 4);
        const raw = atob((value + padding).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(raw, character => character.charCodeAt(0));
    };

    const matchesVapidKey = (subscription, publicKey) => {
        const current = subscription?.options?.applicationServerKey;
        if (!current) return false;
        const actual = new Uint8Array(current);
        const expected = decodeVapidKey(publicKey);
        return actual.length === expected.length && actual.every((value, index) => value === expected[index]);
    };

    const setState = (message, enabled = false) => {
        status.textContent = message;
        button.textContent = enabled ? 'Notifications enabled on this device' : 'Enable / repair notifications on this device';
        button.disabled = enabled;
    };

    async function registerPush() {
        if (!('Notification' in window) || !('PushManager' in window) || !('serviceWorker' in navigator)) {
            throw new Error('This browser does not support Web Push notifications.');
        }

        const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent) ||
            (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        if (isIOS && !isStandalone) {
            throw new Error('On iPhone or iPad, first add GaugeIQ to your Home Screen using Safari’s Share menu, then open the installed app and enable notifications here.');
        }

        let permission = Notification.permission;
        if (permission === 'default') permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            throw new Error('Notification permission was not granted. Allow notifications for GaugeIQ in your browser or device settings.');
        }

        const configResponse = await fetch('../api/push-config.php', { cache: 'no-store' });
        if (!configResponse.ok) throw new Error('GaugeIQ could not retrieve its push-notification credentials.');
        const config = await configResponse.json();
        if (!config.publicKey) throw new Error('GaugeIQ push notifications are not configured on the server.');

        const registration = await navigator.serviceWorker.register('service-worker.js', { updateViaCache: 'none' });
        await navigator.serviceWorker.ready;
        let subscription = await registration.pushManager.getSubscription();

        if (subscription && !matchesVapidKey(subscription, config.publicKey)) {
            const removed = await subscription.unsubscribe();
            if (!removed) throw new Error('The old notification connection could not be replaced.');
            subscription = null;
        }

        if (!subscription) {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: decodeVapidKey(config.publicKey)
            });
        }

        const saveResponse = await fetch('../api/subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(subscription.toJSON())
        });
        const saveResult = await saveResponse.json().catch(() => ({}));
        if (!saveResponse.ok || saveResult.ok !== true) {
            throw new Error(saveResult.error || 'GaugeIQ could not save this device’s notification subscription.');
        }

        setState('This device is registered for GaugeIQ push notifications. Use “Test notification” below to verify delivery.', true);
        window.setTimeout(() => window.location.reload(), 1200);
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        button.textContent = 'Connecting…';
        status.textContent = 'Registering this device with GaugeIQ…';
        try {
            await registerPush();
        } catch (error) {
            status.textContent = error instanceof Error ? error.message : 'GaugeIQ could not enable notifications.';
            button.textContent = 'Enable / repair notifications on this device';
            button.disabled = false;
        }
    });

    if (!('Notification' in window) || !('PushManager' in window)) {
        setState('This browser does not support Web Push notifications.');
        button.disabled = true;
        return;
    }
    if (Notification.permission === 'denied') {
        setState('Notifications are blocked in browser or device settings. Allow them there, then return here.');
        return;
    }
    if (Notification.permission === 'granted') {
        navigator.serviceWorker.getRegistration().then(async registration => {
            const subscription = registration ? await registration.pushManager.getSubscription() : null;
            if (subscription) {
                setState('This browser has a local notification subscription. Click to verify or repair its server connection.', false);
            } else {
                setState('Permission is allowed, but this browser is not registered with GaugeIQ yet.');
            }
        }).catch(() => {
            setState('Notification permission is allowed. Click to register or repair this device.');
        });
    }
})();
