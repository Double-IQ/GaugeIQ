import * as THREE from 'https://unpkg.com/three@0.180.0/build/three.module.js';

(() => {
    'use strict';
    const root = document.getElementById('waveBuoyScene');
    if (!root) return;

    const canvas = root.querySelector('canvas');
    const viewport = root.querySelector('.wave-buoy-viewport');
    const resetButton = root.querySelector('[data-wave-reset]');
    const status = root.querySelector('[data-wave-status]');
    const overlay = root.querySelector('.wave-buoy-overlay');
    if (!canvas || !viewport) return;

    // Nahoon Beach marine-model feed (same-origin GaugeIQ proxy used by Surf Report).
    const marineEndpoint = '/api/open-meteo-proxy.php?';
    const marineParams = new URLSearchParams({
        endpoint: 'marine',
        latitude: '-32.9895',
        longitude: '27.9505',
        hourly: 'sea_surface_temperature,wave_height,wave_direction,wave_period,wind_wave_height,wind_wave_direction,wind_wave_period,swell_wave_height,swell_wave_direction,swell_wave_period',
        forecast_days: '2',
        timezone: 'Africa/Johannesburg'
    });
    let liveMarine = null;
    let marineRefreshTimer = 0;
    let marineRequestInFlight = false;
    let waveAmplitude = 0.38;
    let wavePeriodSeconds = 9;
    let waveDirectionRadians = Math.PI;
    let swellAmplitude = 0.12;
    let swellPeriodSeconds = 11;
    let swellDirectionRadians = Math.PI * 0.7;

    function setMarineStatus(label, detail) {
        if (status) status.textContent = label;
        if (overlay) overlay.textContent = detail;
    }

    async function refreshMarineData() {
        if (marineRequestInFlight) return;
        marineRequestInFlight = true;
        try {
            const response = await fetch(marineEndpoint + marineParams.toString(), { cache: 'no-store' });
            if (!response.ok) throw new Error('Marine model HTTP ' + response.status);
            const payload = await response.json();
            const hourly = payload.hourly;
            if (!hourly || !Array.isArray(hourly.time) || !Array.isArray(hourly.wave_height) ||
                !Array.isArray(hourly.wave_period) || !Array.isArray(hourly.wave_direction)) {
                throw new Error('Marine model returned incomplete wave data');
            }
            const now = Date.now();
            // Use the closest model-valid hour, not the first future hour.
            // This avoids applying a forecast hour early when the request
            // happens near the half-hour boundary.
            let index = 0;
            let closestDelta = Infinity;
            for (let i = 0; i < hourly.time.length; i++) {
                const stamp = new Date(hourly.time[i]).getTime();
                if (!Number.isFinite(stamp)) continue;
                const delta = Math.abs(stamp - now);
                if (delta < closestDelta) {
                    closestDelta = delta;
                    index = i;
                }
            }
            const finite = value => value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)) ? Number(value) : null;
            const seaTemperature = finite(hourly.sea_surface_temperature?.[index]);
            const totalHeight = finite(hourly.wave_height[index]);
            const totalPeriod = finite(hourly.wave_period[index]);
            const totalDirection = finite(hourly.wave_direction[index]);
            if (totalHeight === null || totalPeriod === null || totalDirection === null) throw new Error('Current wave values unavailable');

            // Render the two physical components separately. `wave_height` is
            // the combined sea state; using it as the wind-wave component and
            // then adding swell would count swell twice. Prefer the dedicated
            // wind-wave fields, with the combined fields as a compatibility
            // fallback for providers that omit component data.
            const windHeight = finite(hourly.wind_wave_height?.[index]) ?? totalHeight;
            const windPeriod = finite(hourly.wind_wave_period?.[index]) ?? totalPeriod;
            const windDirection = finite(hourly.wind_wave_direction?.[index]) ?? totalDirection;
            const swellHeight = finite(hourly.swell_wave_height?.[index]);
            const swellPeriod = finite(hourly.swell_wave_period?.[index]);
            const swellDirection = finite(hourly.swell_wave_direction?.[index]);
            liveMarine = { seaTemperature, height: totalHeight, windHeight, windPeriod, windDirection, swellHeight, swellPeriod, swellDirection, time: hourly.time[index] };

            // Each component has its own height, wavelength, period and travel
            // direction. Keep the established visual scale while letting the
            // shorter wind sea ride over the longer underlying swell.
            // Marine directions are reported as "coming from"; the surface
            // travels in the opposite direction.
            waveAmplitude = THREE.MathUtils.clamp(windHeight * 0.43, 0.12, 1.25);
            wavePeriodSeconds = THREE.MathUtils.clamp(windPeriod, 4, 20);
            waveDirectionRadians = THREE.MathUtils.degToRad((windDirection + 180) % 360);
            swellAmplitude = swellHeight === null ? waveAmplitude * 0.28 :
                THREE.MathUtils.clamp(swellHeight * 0.43, 0.04, 0.48);
            swellPeriodSeconds = swellPeriod === null ? wavePeriodSeconds * 1.2 :
                THREE.MathUtils.clamp(swellPeriod, 5, 22);
            swellDirectionRadians = THREE.MathUtils.degToRad(((swellDirection ?? windDirection) + 180) % 360);

            const stamp = new Date(liveMarine.time).toLocaleTimeString('en-ZA', {
                hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Johannesburg'
            });
            setMarineStatus('MODEL DATA · ONLINE',
                'SEA TEMP ' + (seaTemperature === null ? 'N/A' : seaTemperature.toFixed(1) + ' °C') + ' · WAVE HEIGHT ' + totalHeight.toFixed(1) + ' M · WIND ' + windHeight.toFixed(1) + ' M / ' + Math.round(windPeriod) + ' S · SWELL ' +
                (swellHeight === null ? 'N/A' : swellHeight.toFixed(1) + ' M') + ' / ' +
                (swellPeriod === null ? 'N/A' : Math.round(swellPeriod) + ' S') + ' · ' + stamp);
        } catch (error) {
            // Keep the last valid marine state if a refresh fails; only show simulation
            // when no valid model response has ever been received.
            if (!liveMarine) setMarineStatus('MODEL OFFLINE · SIMULATION', 'MARINE FEED UNAVAILABLE · SIMULATED WAVES');
            else setMarineStatus('MODEL DATA · STALE', 'LAST MODEL DATA · ' + liveMarine.height.toFixed(1) + ' M · RETRYING');
        } finally {
            marineRequestInFlight = false;
        }
    }
    refreshMarineData();
    marineRefreshTimer = window.setInterval(refreshMarineData, 30 * 60 * 1000);

    let renderer;
    try {
        renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: false, powerPreference: 'low-power' });
    } catch (error) {
        if (status) status.textContent = '3D VIEW UNAVAILABLE ON THIS DEVICE';
        root.classList.add('wave-buoy-unavailable');
        return;
    }

    const scene = new THREE.Scene();
    scene.background = new THREE.Color(0x06182b);
    scene.fog = new THREE.Fog(0x06182b, 52, 125);

    const camera = new THREE.PerspectiveCamera(42, 1, 0.1, 120);
    const target = new THREE.Vector3(0, 0.85, 0);
    let yaw = 0;
    let pitch = 0.43;
    let distance = 22;

    scene.add(new THREE.HemisphereLight(0x9cc9df, 0x071b2b, 2.0));
    const keyLight = new THREE.DirectionalLight(0xffd7a0, 3.1);
    keyLight.position.set(-8, 13, 7);
    scene.add(keyLight);
    const rimLight = new THREE.DirectionalLight(0x39a9d0, 1.7);
    rimLight.position.set(7, 5, -10);
    scene.add(rimLight);

    const oceanGeometry = new THREE.PlaneGeometry(76, 76, 144, 144);
    oceanGeometry.rotateX(-Math.PI / 2);
    const oceanMaterial = new THREE.MeshStandardMaterial({
        color: 0x087f9e,
        roughness: 0.34,
        metalness: 0.12,
        emissive: 0x023044,
        emissiveIntensity: 0.42,
        side: THREE.DoubleSide
    });
    const ocean = new THREE.Mesh(oceanGeometry, oceanMaterial);
    ocean.position.y = -0.06;
    scene.add(ocean);

    // Triangular wire mesh. The ocean and wire vertices use the same
    // shear transform, so the grid sits exactly on the blue water surface.
    // Each parallelogram uses its shorter diagonal (b-c), joining the two
    // closest corners at the short ends rather than the long a-d diagonal.
    const gridStride = 4;
    const gridSide = 145;
    const gridIndices = [];
    for (let row = 0; row < gridSide - gridStride; row += gridStride) {
        for (let col = 0; col < gridSide - gridStride; col += gridStride) {
            const a = row * gridSide + col;
            const b = a + gridStride;
            const c = a + gridSide * gridStride;
            const d = c + gridStride;
            // Cell perimeter plus the shorter b-c diagonal: triangles a-b-c and b-d-c.
            gridIndices.push(a, b, b, d, d, c, c, a, b, c);
        }
    }
    const wirePositions = new Float32Array(gridIndices.length * 3);
    const wireGeometry = new THREE.BufferGeometry();
    wireGeometry.setAttribute('position', new THREE.BufferAttribute(wirePositions, 3));
    const wireMaterial = new THREE.LineBasicMaterial({
        color: 0x9beaff,
        transparent: true,
        opacity: 0.82,
        depthTest: true,
        depthWrite: false
    });
    const oceanWireframe = new THREE.LineSegments(wireGeometry, wireMaterial);
    oceanWireframe.renderOrder = 3;
    scene.add(oceanWireframe);

    const buoy = new THREE.Group();
    scene.add(buoy);
    const orange = new THREE.MeshStandardMaterial({ color: 0xff702d, roughness: 0.38, metalness: 0.12 });
    const orangeLight = new THREE.MeshStandardMaterial({ color: 0xffa34f, emissive: 0x6a2100, emissiveIntensity: 0.28 });
    const dark = new THREE.MeshStandardMaterial({ color: 0x142c3b, roughness: 0.48, metalness: 0.55 });
    const yellow = new THREE.MeshStandardMaterial({ color: 0xffd15c, emissive: 0x5a3000, emissiveIntensity: 0.2 });
    const beaconLensMaterial = new THREE.MeshStandardMaterial({
        color: 0xffc45e, emissive: 0xff8a24, emissiveIntensity: 2.8,
        roughness: 0.2, metalness: 0.05
    });
    const beaconGlowMaterial = new THREE.MeshBasicMaterial({
        color: 0xffa52e, transparent: true, opacity: 0.28,
        blending: THREE.AdditiveBlending, depthWrite: false
    });
    const white = new THREE.MeshStandardMaterial({ color: 0xe8f2ef, roughness: 0.36 });

    const keel = new THREE.Mesh(new THREE.CylinderGeometry(0.24, 0.34, 0.5, 24), dark);
    keel.position.y = 0.22;
    buoy.add(keel);
    const float = new THREE.Mesh(new THREE.CylinderGeometry(0.66, 0.56, 0.55, 32), orange);
    float.position.y = 0.62;
    buoy.add(float);
    const deck = new THREE.Mesh(new THREE.CylinderGeometry(0.43, 0.48, 0.16, 32), dark);
    deck.position.y = 0.98;
    buoy.add(deck);
    const upper = new THREE.Mesh(new THREE.CylinderGeometry(0.22, 0.29, 0.48, 24), orangeLight);
    upper.position.y = 1.27;
    buoy.add(upper);
    const mast = new THREE.Mesh(new THREE.CylinderGeometry(0.035, 0.055, 0.95, 12), dark);
    mast.position.y = 1.96;
    buoy.add(mast);
    const antenna = new THREE.Mesh(new THREE.CylinderGeometry(0.018, 0.018, 0.48, 8), white);
    antenna.position.y = 2.72;
    buoy.add(antenna);
    const beacon = new THREE.Mesh(new THREE.SphereGeometry(0.145, 24, 20), beaconLensMaterial);
    beacon.position.y = 3.02;
    buoy.add(beacon);
    const beaconGlow = new THREE.Mesh(new THREE.SphereGeometry(0.31, 20, 16), beaconGlowMaterial);
    beaconGlow.position.copy(beacon.position);
    buoy.add(beaconGlow);
    const beaconLight = new THREE.PointLight(0xffa52e, 0, 8, 2);
    beaconLight.position.copy(beacon.position);
    buoy.add(beaconLight);
    const topTip = new THREE.Mesh(new THREE.SphereGeometry(0.035, 12, 10), orangeLight);
    topTip.position.y = 3.27;
    buoy.add(topTip);
    const band = new THREE.Mesh(new THREE.TorusGeometry(0.63, 0.035, 8, 40), yellow);
    band.rotation.x = Math.PI / 2;
    band.position.y = 0.78;
    buoy.add(band);

    const positions = oceanGeometry.attributes.position;
    const basePositions = positions.array.slice();
    // Preserve the established GaugeIQ wave shape and scale. Buoy dynamics
    // are modelled separately and must not alter the ocean surface.
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const waveHeight = (x, z, time) => {
        const primaryAlong = x * Math.cos(waveDirectionRadians) + z * Math.sin(waveDirectionRadians);
        const swellAlong = x * Math.cos(swellDirectionRadians) + z * Math.sin(swellDirectionRadians);
        const primaryK = 2 * Math.PI / THREE.MathUtils.clamp(wavePeriodSeconds * 1.8, 10, 34);
        const swellK = 2 * Math.PI / THREE.MathUtils.clamp(swellPeriodSeconds * 1.8, 10, 38);
        const primary = waveAmplitude * Math.sin(primaryAlong * primaryK - time * (2 * Math.PI / wavePeriodSeconds));
        const secondary = swellAmplitude * Math.sin(swellAlong * swellK - time * (2 * Math.PI / swellPeriodSeconds) + 0.7);
        const crossChop = waveAmplitude * 0.13 * Math.sin((x - z) * 0.19 + time * 0.55);
        return primary + secondary + crossChop;
    };
    // Horizontal orbital motion uses the same two travelling wave components
    // as the rendered surface. This keeps the buoy's surge coupled to the
    // wave field instead of adding an unrelated sway oscillator.
    const waveOrbitalDisplacement = (x, z, time) => {
        const primaryAlong = x * Math.cos(waveDirectionRadians) + z * Math.sin(waveDirectionRadians);
        const swellAlong = x * Math.cos(swellDirectionRadians) + z * Math.sin(swellDirectionRadians);
        const primaryK = 2 * Math.PI / THREE.MathUtils.clamp(wavePeriodSeconds * 1.8, 10, 34);
        const swellK = 2 * Math.PI / THREE.MathUtils.clamp(swellPeriodSeconds * 1.8, 10, 38);
        const primaryPhase = primaryAlong * primaryK - time * (2 * Math.PI / wavePeriodSeconds);
        const swellPhase = swellAlong * swellK - time * (2 * Math.PI / swellPeriodSeconds) + 0.7;
        return {
            x: -waveAmplitude * Math.cos(primaryPhase) * Math.cos(waveDirectionRadians) -
                swellAmplitude * Math.cos(swellPhase) * Math.cos(swellDirectionRadians),
            z: -waveAmplitude * Math.cos(primaryPhase) * Math.sin(waveDirectionRadians) -
                swellAmplitude * Math.cos(swellPhase) * Math.sin(swellDirectionRadians)
        };
    };

    function updateCamera() {
        const horizontal = Math.cos(pitch) * distance;
        camera.position.set(
            Math.sin(yaw) * horizontal,
            Math.sin(pitch) * distance + 0.35,
            Math.cos(yaw) * horizontal
        );
        camera.lookAt(target);
    }
    updateCamera();

    function resize() {
        const width = Math.max(1, viewport.clientWidth);
        const height = Math.max(1, viewport.clientHeight);
        renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));
        renderer.setSize(width, height, false);
        camera.aspect = width / height;
        camera.fov = width < 520 ? 48 : 42;
        camera.updateProjectionMatrix();
    }
    const resizeObserver = new ResizeObserver(resize);
    resizeObserver.observe(viewport);
    resize();

    const activePointers = new Map();
    let lastPinchDistance = 0;
    let lastPointer = null;
    canvas.addEventListener('pointerdown', event => {
        canvas.setPointerCapture(event.pointerId);
        activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (activePointers.size === 1) lastPointer = { x: event.clientX, y: event.clientY };
        if (activePointers.size === 2) {
            const points = [...activePointers.values()];
            lastPinchDistance = Math.hypot(points[0].x - points[1].x, points[0].y - points[1].y);
        }
    });
    canvas.addEventListener('pointermove', event => {
        if (!activePointers.has(event.pointerId)) return;
        activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (activePointers.size === 1 && lastPointer) {
            yaw -= (event.clientX - lastPointer.x) * 0.006;
            pitch = THREE.MathUtils.clamp(pitch + (event.clientY - lastPointer.y) * 0.0045, 0.08, 1.18);
            updateCamera();
            lastPointer = { x: event.clientX, y: event.clientY };
        } else if (activePointers.size === 2) {
            const points = [...activePointers.values()];
            const nextDistance = Math.hypot(points[0].x - points[1].x, points[0].y - points[1].y);
            if (lastPinchDistance > 0) {
                distance = THREE.MathUtils.clamp(distance * (lastPinchDistance / nextDistance), 12, 36);
                updateCamera();
            }
            lastPinchDistance = nextDistance;
        }
    });
    const releasePointer = event => {
        activePointers.delete(event.pointerId);
        lastPointer = activePointers.size === 1 ? [...activePointers.values()][0] : null;
        lastPinchDistance = 0;
    };
    canvas.addEventListener('pointerup', releasePointer);
    canvas.addEventListener('pointercancel', releasePointer);
    canvas.addEventListener('wheel', event => {
        event.preventDefault();
        distance = THREE.MathUtils.clamp(distance + event.deltaY * 0.018, 12, 36);
        updateCamera();
    }, { passive: false });

    if (resetButton) resetButton.addEventListener('click', () => {
        yaw = 0;
        pitch = 0.43;
        distance = 22;
        updateCamera();
    });

    let frame = 0;
    const clock = new THREE.Clock();
    let previousFrameTime = 0;
    let buoyVerticalOffset = 0;
    let buoyVerticalVelocity = 0;
    let buoyRoll = 0;
    let buoyRollVelocity = 0;
    let buoyPitch = 0;
    let buoyPitchVelocity = 0;
    let buoyYaw = 0;
    let buoySurgeX = 0;
    let buoySurgeZ = 0;
    let buoySurgeVelocityX = 0;
    let buoySurgeVelocityZ = 0;
    // Eight stations distributed around the float's actual footprint.
    // Sampling the moving hull footprint (rather than four fixed world points)
    // gives the restoring forces and moments a consistent local reference.
    const buoyancyStations = [
        { x: -0.52, z: -0.30, weight: 0.125 },
        { x: -0.52, z:  0.30, weight: 0.125 },
        { x:  0.52, z: -0.30, weight: 0.125 },
        { x:  0.52, z:  0.30, weight: 0.125 },
        { x: -0.34, z: -0.52, weight: 0.125 },
        { x:  0.34, z: -0.52, weight: 0.125 },
        { x: -0.34, z:  0.52, weight: 0.125 },
        { x:  0.34, z:  0.52, weight: 0.125 }
    ];
    function animate() {
        frame = requestAnimationFrame(animate);
        // Absolute simulation time gives every device the same synthetic
        // wave phase at the same instant; opening/reopening the card cannot
        // restart the wave field at an unrelated point in its cycle.
        const time = Date.now() / 1000;
        const deltaTime = Math.min(0.04, Math.max(0, clock.getElapsedTime() - previousFrameTime));
        previousFrameTime = clock.getElapsedTime();
        for (let i = 0; i < positions.count; i++) {
            // Apply the identical slant to the blue ocean surface and wire
            // mesh, then sample the wave at that transformed world position.
            const x = basePositions[i * 3];
            const z = basePositions[i * 3 + 2];
            const slantedX = x + z * 0.85;
            positions.array[i * 3] = slantedX;
            positions.array[i * 3 + 1] = waveHeight(slantedX, z, time);
        }
        positions.needsUpdate = true;
        oceanGeometry.computeVertexNormals();

        const wireAttribute = wireGeometry.attributes.position;
        for (let i = 0; i < gridIndices.length; i++) {
            const vertex = gridIndices[i];
            const x = basePositions[vertex * 3];
            const z = basePositions[vertex * 3 + 2];
            const offset = i * 3;
            const slantedX = x + z * 0.85;
            wirePositions[offset] = slantedX;
            wirePositions[offset + 1] = waveHeight(slantedX, z, time);
            wirePositions[offset + 2] = z;
        }
        wireAttribute.needsUpdate = true;

        // Integrate water height across the eight buoyancy stations. Their
        // average drives heave; the opposing pairs generate roll and pitch
        // moments. A damped spring represents hull displacement and mooring
        // restraint, so the buoy lags the crest and settles through troughs.
        let meanWater = 0;
        let leftWater = 0;
        let rightWater = 0;
        let nearWater = 0;
        let farWater = 0;
        for (const station of buoyancyStations) {
            // Rotate each sampling point with the hull and translate it with
            // the moored buoy before querying the exact rendered wave surface.
            const localX = station.x * Math.cos(buoyYaw) + station.z * Math.sin(buoyYaw);
            const localZ = -station.x * Math.sin(buoyYaw) + station.z * Math.cos(buoyYaw);
            const sampleX = buoySurgeX + localX;
            const sampleZ = buoySurgeZ + localZ;
            const h = waveHeight(sampleX, sampleZ, time);
            meanWater += h * station.weight;
            if (station.x < 0) leftWater += h * station.weight * 4;
            else rightWater += h * station.weight * 4;
            if (station.z < 0) nearWater += h * station.weight * 4;
            else farWater += h * station.weight * 4;
        }
        // Hydrostatic restoring force: displaced-water error acts like
        // buoyancy, while velocity damping represents water resistance.
        // The hull is deliberately slower than the passing surface, rather
        // than being locked to each crest.
        const heaveError = meanWater - buoyVerticalOffset;
        const heaveAcceleration = heaveError * 5.8 - buoyVerticalVelocity * 2.9;
        buoyVerticalVelocity += heaveAcceleration * deltaTime;
        buoyVerticalOffset += buoyVerticalVelocity * deltaTime;
        buoy.position.y = buoyVerticalOffset + ocean.position.y - 0.40;

        // A moored float moves with near-surface orbital water motion, but
        // its tether and mass resist following every crest perfectly.
        const orbital = waveOrbitalDisplacement(0, 0, time);
        const surgeTargetX = THREE.MathUtils.clamp(orbital.x * 0.34, -0.42, 0.42);
        const surgeTargetZ = THREE.MathUtils.clamp(orbital.z * 0.34, -0.42, 0.42);
        const surgeAccelerationX = (surgeTargetX - buoySurgeX) * 2.6 - buoySurgeVelocityX * 1.9;
        const surgeAccelerationZ = (surgeTargetZ - buoySurgeZ) * 2.6 - buoySurgeVelocityZ * 1.9;
        buoySurgeVelocityX += surgeAccelerationX * deltaTime;
        buoySurgeVelocityZ += surgeAccelerationZ * deltaTime;
        buoySurgeX += buoySurgeVelocityX * deltaTime;
        buoySurgeZ += buoySurgeVelocityZ * deltaTime;
        buoy.position.x = buoySurgeX;
        buoy.position.z = buoySurgeZ;

        // Wave-face torque is derived from differential buoyancy on opposite
        // sides of the hull. Angular inertia and damping prevent instant
        // alignment with the surface and create natural roll/pitch lag.
        const targetRoll = THREE.MathUtils.clamp(
            Math.atan((rightWater - leftWater) / 0.96) * 1.15, -0.34, 0.34
        );
        const targetPitch = THREE.MathUtils.clamp(
            -Math.atan((farWater - nearWater) / 0.96) * 1.10, -0.30, 0.30
        );
        const rollAcceleration = (targetRoll - buoyRoll) * 6.2 - buoyRollVelocity * 2.6;
        const pitchAcceleration = (targetPitch - buoyPitch) * 5.8 - buoyPitchVelocity * 2.4;
        buoyRollVelocity += rollAcceleration * deltaTime;
        buoyPitchVelocity += pitchAcceleration * deltaTime;
        buoyRoll += buoyRollVelocity * deltaTime;
        buoyPitch += buoyPitchVelocity * deltaTime;
        buoy.rotation.z = buoyRoll;
        buoy.rotation.x = buoyPitch;
        // Yaw follows the changing wave direction across the float rather
        // than an unrelated decorative oscillator.
        const headingError = Math.atan2(rightWater - leftWater, farWater - nearWater);
        const targetYaw = THREE.MathUtils.clamp(headingError * 0.12, -0.10, 0.10);
        const yawError = targetYaw - buoyYaw;
        buoyYaw += yawError * Math.min(1, deltaTime * 1.8);
        buoy.rotation.y = buoyYaw;

        // Distinct navigation-light pulse: bright flash, then a clear dark interval.
        const flashPhase = (time % 2.4);
        const beaconOn = flashPhase < 0.42;
        const beaconPulse = beaconOn ? (0.72 + 0.28 * Math.sin((flashPhase / 0.42) * Math.PI)) : 0;
        beaconLensMaterial.emissiveIntensity = beaconOn ? 2.8 + beaconPulse * 1.8 : 0.08;
        beaconGlowMaterial.opacity = 0.025 + beaconPulse * 0.42;
        beaconGlow.scale.setScalar(0.78 + beaconPulse * 0.48);
        beaconLight.intensity = beaconPulse * 4.5;
        renderer.render(scene, camera);
    }
    // Keep the Three.js simulation idle unless this scene is on-screen.
    // Marine data refresh remains on its existing 30-minute schedule.
    let sceneVisible = false;
    const syncAnimation = () => {
        const shouldRun = sceneVisible && !document.hidden;
        if (shouldRun && !frame) {
            previousFrameTime = clock.getElapsedTime();
            frame = requestAnimationFrame(animate);
        } else if (!shouldRun && frame) {
            cancelAnimationFrame(frame);
            frame = 0;
        }
    };
    const visibilityObserver = 'IntersectionObserver' in window
        ? new IntersectionObserver(entries => {
            sceneVisible = entries.some(entry => entry.isIntersecting);
            syncAnimation();
        }, { threshold: 0.01 })
        : null;
    if (visibilityObserver) visibilityObserver.observe(root);
    else sceneVisible = true;
    document.addEventListener('visibilitychange', syncAnimation);
    syncAnimation();

    window.addEventListener('pagehide', () => {
        cancelAnimationFrame(frame);
        document.removeEventListener('visibilitychange', syncAnimation);
        if (visibilityObserver) visibilityObserver.disconnect();
        cancelAnimationFrame(frame);
        window.clearInterval(marineRefreshTimer);
        resizeObserver.disconnect();
        renderer.dispose();
        oceanGeometry.dispose();
        oceanMaterial.dispose();
        wireGeometry.dispose();
        wireMaterial.dispose();
        beaconLensMaterial.dispose();
        beaconGlowMaterial.dispose();
    }, { once: true });
})();
