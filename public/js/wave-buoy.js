import * as THREE from 'https://unpkg.com/three@0.180.0/build/three.module.js';

(() => {
    'use strict';
    const root = document.getElementById('waveBuoyScene');
    if (!root) return;

    const canvas = root.querySelector('canvas');
    const viewport = root.querySelector('.wave-buoy-viewport');
    const resetButton = root.querySelector('[data-wave-reset]');
    const status = root.querySelector('[data-wave-status]');
    if (!canvas || !viewport) return;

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

    // A separate, decimated grid follows the same wave surface. This keeps
    // the reference-style wireframe clearly visible without drawing every
    // triangle edge in the dense ocean mesh.
    const gridStride = 4;
    const gridSide = 145;
    const gridIndices = [];
    for (let row = 0; row < gridSide; row += gridStride) {
        for (let col = 0; col < gridSide - gridStride; col += gridStride) {
            const a = row * gridSide + col;
            gridIndices.push(a, a + gridStride);
        }
    }
    for (let col = 0; col < gridSide; col += gridStride) {
        for (let row = 0; row < gridSide - gridStride; row += gridStride) {
            const a = row * gridSide + col;
            gridIndices.push(a, a + gridSide * gridStride);
        }
    }
    const wirePositions = new Float32Array(gridIndices.length * 3);
    const wireGeometry = new THREE.BufferGeometry();
    wireGeometry.setAttribute('position', new THREE.BufferAttribute(wirePositions, 3));
    const wireMaterial = new THREE.LineBasicMaterial({
        color: 0x8deaff,
        transparent: true,
        opacity: 0.68,
        depthWrite: false
    });
    const oceanWireframe = new THREE.LineSegments(wireGeometry, wireMaterial);
    oceanWireframe.position.y = ocean.position.y + 0.008;
    oceanWireframe.renderOrder = 2;
    scene.add(oceanWireframe);

    const buoy = new THREE.Group();
    scene.add(buoy);
    const orange = new THREE.MeshStandardMaterial({ color: 0xff702d, roughness: 0.38, metalness: 0.12 });
    const orangeLight = new THREE.MeshStandardMaterial({ color: 0xffa34f, emissive: 0x6a2100, emissiveIntensity: 0.28 });
    const dark = new THREE.MeshStandardMaterial({ color: 0x142c3b, roughness: 0.48, metalness: 0.55 });
    const yellow = new THREE.MeshStandardMaterial({ color: 0xffd15c, emissive: 0x5a3000, emissiveIntensity: 0.2 });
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
    const beacon = new THREE.Mesh(new THREE.SphereGeometry(0.16, 20, 16), yellow);
    beacon.position.y = 2.47;
    buoy.add(beacon);
    const antenna = new THREE.Mesh(new THREE.CylinderGeometry(0.018, 0.018, 0.52, 8), white);
    antenna.position.y = 2.82;
    buoy.add(antenna);
    const topTip = new THREE.Mesh(new THREE.SphereGeometry(0.045, 12, 10), orangeLight);
    topTip.position.y = 3.09;
    buoy.add(topTip);
    const band = new THREE.Mesh(new THREE.TorusGeometry(0.63, 0.035, 8, 40), yellow);
    band.rotation.x = Math.PI / 2;
    band.position.y = 0.78;
    buoy.add(band);

    const positions = oceanGeometry.attributes.position;
    const basePositions = positions.array.slice();
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const waveHeight = (x, z, time) =>
        0.38 * Math.sin(x * 0.22 + time * 0.82) +
        0.24 * Math.sin(z * 0.31 - time * 0.64) +
        0.16 * Math.sin((x + z) * 0.17 + time * 0.48);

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
    function animate() {
        frame = requestAnimationFrame(animate);
        const time = reducedMotion ? 0 : clock.getElapsedTime();
        for (let i = 0; i < positions.count; i++) {
            // PlaneGeometry is rotated onto the XZ ocean plane, so its
            // local Y vertex component is the world-space vertical axis.
            const x = basePositions[i * 3];
            const z = basePositions[i * 3 + 2];
            positions.array[i * 3 + 1] = waveHeight(x, z, time);
        }
        positions.needsUpdate = true;
        oceanGeometry.computeVertexNormals();

        const wireAttribute = wireGeometry.attributes.position;
        for (let i = 0; i < gridIndices.length; i++) {
            const vertex = gridIndices[i];
            const x = basePositions[vertex * 3];
            const z = basePositions[vertex * 3 + 2];
            const offset = i * 3;
            wirePositions[offset] = x;
            wirePositions[offset + 1] = waveHeight(x, z, time);
            wirePositions[offset + 2] = z;
        }
        wireAttribute.needsUpdate = true;

        const buoyHeight = waveHeight(0, 0, time);
        buoy.position.y = buoyHeight;
        buoy.rotation.z = 0.045 * Math.sin(time * 0.8);
        buoy.rotation.x = 0.035 * Math.cos(time * 0.65);
        renderer.render(scene, camera);
    }
    animate();

    window.addEventListener('pagehide', () => {
        cancelAnimationFrame(frame);
        resizeObserver.disconnect();
        renderer.dispose();
        oceanGeometry.dispose();
        oceanMaterial.dispose();
        wireGeometry.dispose();
        wireMaterial.dispose();
    }, { once: true });
})();
