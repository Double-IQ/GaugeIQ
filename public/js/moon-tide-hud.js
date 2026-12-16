(async () => {
    'use strict';
    const root = document.getElementById('moonTideHud');
    if (!root) return;
    const lat = Number(root.dataset.latitude);
    const lon = Number(root.dataset.longitude);
    const zone = root.dataset.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const validLocation = root.dataset.latitude.trim() !== '' && root.dataset.longitude.trim() !== '' && Number.isFinite(lat) && Number.isFinite(lon) && Math.abs(lat) <= 90 && Math.abs(lon) <= 180;
    const $ = id => document.getElementById(id);
    // Populate the tracker location independently of the 3D marker/WebGL render.
    const orbitLocationReadout = document.getElementById('mthOrbitLocation');
    if (orbitLocationReadout) {
        orbitLocationReadout.textContent = validLocation ? lat.toFixed(2) + ', ' + lon.toFixed(2) : 'LOCATION UNAVAILABLE';
    }
    const debugPanel = document.getElementById('moonTideDebugPanel');
    const debugOutput = document.getElementById('moonTideDebugOutput');
    const debugState = document.getElementById('moonTideDebugState');
    const debugLines = [];
    const debugValue = value => {
        try { return typeof value === 'string' ? value : JSON.stringify(value, null, 2); }
        catch (_) { return String(value); }
    };
    const renderDebug = () => {
        if (!debugOutput) return;
        debugOutput.textContent = debugLines.slice(-80).join('\n');
        if (debugState) debugState.textContent = debugLines.length ? 'LIVE' : 'COLLECTING';
    };
    const tideLog = (label, detail = '') => {
        const stamp = new Date().toISOString();
        debugLines.push('[' + stamp + '] ' + label + (detail ? '\n' + debugValue(detail) : ''));
        renderDebug();
    };
    const addServerDiagnostics = snapshot => {
        const tides = snapshot?.tides || {};
        const diagnostics = tides.diagnostics || {};
        tideLog('SNAPSHOT SUMMARY', {
            generated_at: snapshot?.generatedAt || null,
            location: snapshot?.locationName || null,
            location_id: snapshot?.locationId ?? null,
            coordinates: { latitude: snapshot?.latitude ?? null, longitude: snapshot?.longitude ?? null },
            snapshot_age_minutes: snapshot?.generatedAt ? Math.round((Date.now() - Date.parse(snapshot.generatedAt)) / 60000) : null,
            tide_error: tides.error || null,
            station: diagnostics.extremes || tides.extremes?.station || null,
            timeline_diagnostics: diagnostics.timeline || null,
            extremes_payload_present: !!tides.extremes,
            timeline_payload_present: !!tides.timeline,
            timeline_sample_count: Array.isArray(tides.timeline?.timeline) ? tides.timeline.timeline.length : null
        });
    };
    window.addEventListener('error', event => tideLog('BROWSER ERROR', {
        message: event.message, source: event.filename, line: event.lineno, column: event.colno
    }));
    window.addEventListener('unhandledrejection', event => tideLog('UNHANDLED PROMISE REJECTION', event.reason?.stack || event.reason?.message || String(event.reason)));

    let serverSnapshot = null;
    try {
        // The hourly cron snapshot is embedded in the initial dashboard HTML,
        // just like other dashboard data. No second browser request is needed.
        const snapshotNode = $('moonTideSnapshotData');
        serverSnapshot = JSON.parse(snapshotNode?.textContent || 'null');
        if (!serverSnapshot || !serverSnapshot.generatedAt || !serverSnapshot.astronomy || !serverSnapshot.tides) {
            throw new Error('The hourly cron has not produced a usable Moon & Tide snapshot.');
        }
        addServerDiagnostics(serverSnapshot);
    } catch (snapshotError) {
        tideLog('SNAPSHOT READ FAILED', snapshotError?.stack || snapshotError?.message || String(snapshotError));
        const live = root.querySelector('.mth-live');
        if (live) live.textContent = 'SNAPSHOT UNAVAILABLE';
        const status = $('mthTideStatus');
        const message = $('mthTideMessage');
        if (status) status.textContent = 'HOURLY SNAPSHOT UNAVAILABLE';
        if (message) message.textContent = 'GaugeIQ could not read the server-generated Moon & Tide data included with the dashboard. ' + snapshotError.message;
        const graphMessage = $('mthGraphMessage');
        if (graphMessage) { graphMessage.hidden = false; graphMessage.textContent = 'Waiting for the next successful hourly server refresh.'; }
        return;
    }

    function renderSeaTemperature(snapshot) {
        const valueNode = $('mthGraphSeaTemp');
        const metaNode = $('mthGraphSeaTempMeta');
        if (!valueNode || !metaNode) return;
        const times = snapshot?.marine?.hourly?.time;
        const values = snapshot?.marine?.hourly?.sea_surface_temperature;
        const generatedAt = Date.parse(snapshot?.generatedAt || '');
        if (!Array.isArray(times) || !Array.isArray(values) || !Number.isFinite(generatedAt)) {
            valueNode.textContent = '— °C';
            metaNode.textContent = 'MODEL DATA UNAVAILABLE';
            return;
        }
        let selected = null;
        for (let index = 0; index < Math.min(times.length, values.length); index++) {
            const timestamp = Date.parse(times[index]);
            const temperature = Number(values[index]);
            if (!Number.isFinite(timestamp) || !Number.isFinite(temperature)) continue;
            // Prefer the latest model hour at or before the snapshot time.
            if (timestamp <= generatedAt && (!selected || timestamp > selected.timestamp)) {
                selected = { timestamp, temperature };
            }
        }
        if (!selected || generatedAt - selected.timestamp > 3 * 60 * 60 * 1000) {
            valueNode.textContent = '— °C';
            metaNode.textContent = 'NO RECENT MODEL VALUE';
            return;
        }
        valueNode.textContent = selected.temperature.toFixed(1) + ' °C';
        const observedTime = new Intl.DateTimeFormat(undefined, {
            timeZone: zone, hour: '2-digit', minute: '2-digit', hour12: false
        }).format(new Date(selected.timestamp));
        metaNode.textContent = 'OPEN-METEO MODEL · ' + observedTime;
    }
    renderSeaTemperature(serverSnapshot);

    const now = new Date(serverSnapshot.generatedAt);
    // Keep snapshot time for hourly tide/astronomy data, but use the live browser
    // clock as the reference for the interactive Earth–Moon tracker.
    let trackerNow = new Date();
    const astronomySnapshot = serverSnapshot.astronomy;
    const cycle = Number(astronomySnapshot.lunarAgeDays);
    const phase = Number(astronomySnapshot.phase);
    const illumination = Number(astronomySnapshot.illumination);
    const phaseName = String(astronomySnapshot.phaseName);
    const nextFull = new Date(astronomySnapshot.nextFullMoonAt);
    const distance = Number(astronomySnapshot.moonDistanceKm);
    $('mthPhaseName').textContent = phaseName;
    $('mthIllumination').textContent = (illumination * 100).toFixed(1) + '%';
    $('mthLunarAge').textContent = cycle.toFixed(1) + ' DAYS';
    $('mthMoonDistance').textContent = Math.round(distance).toLocaleString() + ' KM';
    $('mthNextFull').textContent = nextFull.toLocaleDateString(undefined, {timeZone:zone,day:'2-digit',month:'short'});
    const disc = $('mthMoonDisc');
    // Apparent lunar diameter changes with Earth–Moon distance, not phase illumination.
    // Normalise the real orbital distance range so perigee is 100% and apogee
    // is about 87.7%, matching the inverse-distance angular-size relationship.
    function setMoonDiscSize(target, distanceKm) {
        if (!target || !Number.isFinite(distanceKm) || distanceKm <= 0) return;
        const perigeeKm = 356500;
        const apogeeKm = 406700;
        const boundedDistance = Math.max(perigeeKm, Math.min(apogeeKm, distanceKm));
        const apparentSize = (perigeeKm / boundedDistance) * 100;
        target.style.setProperty('--mth-moon-size', apparentSize.toFixed(2) + '%');
        target.dataset.apparentSize = apparentSize.toFixed(2);
    }
    setMoonDiscSize(disc, distance);
    // Apparent orientation of lunar north in the selected observer's local sky.
    let lunarSurfaceRotation = validLocation && lat < 0 ? Math.PI : 0;
    function renderLunarDisc(target, lunarPhase, litFraction) {
        // Do not substitute a synthetic grey Moon when the photographic texture is unavailable.
        target.replaceChildren();
        target.style.background = 'transparent';
        target.style.boxShadow = 'none';
        target.dataset.phase=lunarPhase.toFixed(4);
        target.dataset.lunarTexture='unavailable';
        target.setAttribute('role','img');
        target.setAttribute('aria-label',phaseName+', '+(litFraction*100).toFixed(1)+'% illuminated. Lunar surface texture unavailable.');
    }
    if (disc) {
        // NASA LRO WAC global color mosaic served locally (same-origin) for reliable iOS/WebGL texture access.
        // Credit: NASA's Scientific Visualization Studio; Ernie Wright (USRA); Noah Petro (NASA/GSFC).
        // The equirectangular source is centred at 0° lunar longitude.
        renderLunarDisc(disc,phase,illumination);
        const lunarTexture=new Image();
        lunarTexture.crossOrigin='anonymous';
        lunarTexture.onload=()=>{
            try { renderTexturedLunarDisc(disc,phase,illumination,lunarTexture); }
            catch(error) {
                try { renderTexturedLunarDisc2D(disc,phase,illumination,lunarTexture); }
                catch(fallbackError) { renderLunarDisc(disc,phase,illumination); }
            }
        };
        lunarTexture.onerror=()=>renderLunarDisc(disc,phase,illumination);
        lunarTexture.src='/assets/moon-lroc-2k.jpg';
    }

    function renderTexturedLunarDisc(target, lunarPhase, litFraction, textureImage) {
        const size = 320;
        // A canvas cannot switch from a 2D context to WebGL, so replace
        // the procedural fallback canvas with a fresh WebGL canvas.
        const canvas = document.createElement('canvas');
        target.replaceChildren(canvas);
        canvas.width = size;
        canvas.height = size;
        Object.assign(canvas.style, {
            position: 'absolute', inset: '0', width: '100%', height: '100%',
            display: 'block', borderRadius: '50%'
        });
        const gl = canvas.getContext('webgl', { alpha: true, antialias: true, premultipliedAlpha: false });
        if (!gl) throw new Error('WebGL unavailable');

        const vertexSource = `
            attribute vec2 a_position;
            varying vec2 v_uv;
            void main() {
                v_uv = a_position * 0.5 + 0.5;
                gl_Position = vec4(a_position, 0.0, 1.0);
            }
        `;
        const fragmentSource = `
            precision highp float;
            varying vec2 v_uv;
            uniform sampler2D u_texture;
            uniform float u_light_x;
            uniform float u_light_z;
            uniform float u_surface_rotation;
            void main() {
                vec2 p = (v_uv - 0.5) * 2.0;
                float r2 = dot(p, p);
                if (r2 > 1.0) {
                    gl_FragColor = vec4(0.0);
                    return;
                }
                float nz = sqrt(max(0.0, 1.0 - r2));
                vec3 normal = normalize(vec3(p.x, -p.y, nz));
                float diffuse = max(0.0, normal.x * u_light_x + normal.z * u_light_z);
                float limb = 0.82 + 0.18 * nz;
                float lighting = (0.018 + 0.982 * diffuse) * limb;

                // Equirectangular longitude/latitude lookup on the visible sphere.
                // Rotate lunar geography into the configured observer's local sky view
                // without rotating the apparent phase illumination.
                float cr = cos(u_surface_rotation);
                float sr = sin(u_surface_rotation);
                vec3 mapNormal = vec3(normal.x*cr-normal.y*sr,normal.x*sr+normal.y*cr,normal.z);
                float longitude = atan(mapNormal.x, mapNormal.z);
                float latitude = asin(clamp(mapNormal.y, -1.0, 1.0));
                vec2 uv = vec2(longitude / 6.28318530718 + 0.5,
                               0.5 - latitude / 3.14159265359);
                vec3 albedo = texture2D(u_texture, uv).rgb;
                // Slightly neutralise the map's color enhancement while
                // preserving real maria, highlands and crater structure.
                float grey = dot(albedo, vec3(0.299, 0.587, 0.114));
                albedo = mix(vec3(grey), albedo, 0.42);
                gl_FragColor = vec4(albedo * lighting, 1.0);
            }
        `;
        const compile = (type, source) => {
            const shader = gl.createShader(type);
            gl.shaderSource(shader, source);
            gl.compileShader(shader);
            if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) {
                const message = gl.getShaderInfoLog(shader);
                gl.deleteShader(shader);
                throw new Error(message || 'Moon shader compilation failed');
            }
            return shader;
        };
        const program = gl.createProgram();
        gl.attachShader(program, compile(gl.VERTEX_SHADER, vertexSource));
        gl.attachShader(program, compile(gl.FRAGMENT_SHADER, fragmentSource));
        gl.linkProgram(program);
        if (!gl.getProgramParameter(program, gl.LINK_STATUS)) {
            throw new Error(gl.getProgramInfoLog(program) || 'Moon shader link failed');
        }
        gl.useProgram(program);
        const vertices = new Float32Array([-1,-1, 1,-1, -1,1, 1,1]);
        const buffer = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
        gl.bufferData(gl.ARRAY_BUFFER, vertices, gl.STATIC_DRAW);
        const position = gl.getAttribLocation(program, 'a_position');
        gl.enableVertexAttribArray(position);
        gl.vertexAttribPointer(position, 2, gl.FLOAT, false, 0, 0);

        const texture = gl.createTexture();
        gl.bindTexture(gl.TEXTURE_2D, texture);
        gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL, true);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.REPEAT);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, textureImage);

        const angle = Math.PI * 2 * lunarPhase;
        const hemisphere = validLocation && lat >= 0 ? -1 : 1;
        gl.uniform1f(gl.getUniformLocation(program, 'u_light_x'), -Math.sin(angle) * hemisphere);
        gl.uniform1f(gl.getUniformLocation(program, 'u_light_z'), -Math.cos(angle));
        gl.uniform1f(gl.getUniformLocation(program, 'u_surface_rotation'), lunarSurfaceRotation);
        gl.viewport(0, 0, size, size);
        gl.clearColor(0, 0, 0, 0);
        gl.clear(gl.COLOR_BUFFER_BIT);
        gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);

        target.style.setProperty('--mth-phase', String(lunarPhase));
        target.style.setProperty('--mth-illumination', String(litFraction));
        setMoonDiscSize(target, distance);
        target.style.setProperty('--mth-shadow-width', '0%');
        target.dataset.phase = lunarPhase.toFixed(4);
        target.setAttribute('role', 'img');
        target.setAttribute('aria-label', phaseName + ', ' + (litFraction * 100).toFixed(1) + '% illuminated. NASA Lunar Reconnaissance Orbiter surface texture.');
        target.dataset.lunarTexture = 'NASA LRO WAC';
    }
    function renderTexturedLunarDisc2D(target,lunarPhase,litFraction,textureImage) {
        // Canvas fallback for devices without WebGL: project the same real
        // equirectangular lunar map onto a shaded sphere.
        const size=320, source=document.createElement('canvas');
        source.width=textureImage.naturalWidth; source.height=textureImage.naturalHeight;
        const sc=source.getContext('2d',{willReadFrequently:true});
        sc.drawImage(textureImage,0,0);
        const src=sc.getImageData(0,0,source.width,source.height).data;
        const canvas=document.createElement('canvas'); canvas.width=size; canvas.height=size;
        Object.assign(canvas.style,{position:'absolute',inset:'0',width:'100%',height:'100%',display:'block',borderRadius:'50%'});
        const ctx=canvas.getContext('2d'), out=ctx.createImageData(size,size);
        const hemisphere=validLocation&&lat>=0?-1:1, angle=Math.PI*2*lunarPhase;
        const lightX=-Math.sin(angle)*hemisphere, lightZ=-Math.cos(angle);
        const rotation=lunarSurfaceRotation, cr=Math.cos(rotation), sr=Math.sin(rotation);
        const centre=(size-1)/2, radius=size*0.485;
        for(let y=0;y<size;y++){
            const py=-(y-centre)/radius;
            for(let x=0;x<size;x++){
                const px=(x-centre)/radius, r2=px*px+py*py;
                if(r2>1) continue;
                const nz=Math.sqrt(1-r2), diffuse=Math.max(0,px*lightX+nz*lightZ);
                const shade=(0.018+0.982*diffuse)*(0.82+0.18*nz);
                const mx=px*cr-py*sr, my=px*sr+py*cr;
                const longitude=Math.atan2(mx,nz), latitude=Math.asin(Math.max(-1,Math.min(1,my)));
                const sx=Math.max(0,Math.min(source.width-1,Math.floor(((longitude/(2*Math.PI)+0.5)*source.width)%source.width)));
                const sy=Math.max(0,Math.min(source.height-1,Math.floor((0.5-latitude/Math.PI)*source.height)));
                const si=(sy*source.width+sx)*4, di=(y*size+x)*4;
                const grey=src[si]*0.299+src[si+1]*0.587+src[si+2]*0.114;
                for(let k=0;k<3;k++) out.data[di+k]=Math.round((src[si+k]*0.58+grey*0.42)*shade);
                out.data[di+3]=255;
            }
        }
        ctx.putImageData(out,0,0); target.replaceChildren(canvas);
        target.style.setProperty('--mth-phase',String(lunarPhase));
        target.style.setProperty('--mth-illumination',String(litFraction));
        setMoonDiscSize(target, distance);
        target.style.setProperty('--mth-shadow-width','0%');
        target.dataset.phase=lunarPhase.toFixed(4);
        target.dataset.lunarTexture='NASA LRO WAC (2D)';
        target.setAttribute('role','img');
        target.setAttribute('aria-label',phaseName+', '+(litFraction*100).toFixed(1)+'% illuminated. NASA LRO lunar surface texture.');
    }

    function solarEvent(day, latitude, longitude, sunrise) {
        const n = Math.floor((Date.UTC(day.getUTCFullYear(),day.getUTCMonth(),day.getUTCDate()) - Date.UTC(day.getUTCFullYear(),0,0)) / 86400000);
        const lngHour = longitude / 15;
        const t = n + ((sunrise ? 6 : 18) - lngHour) / 24;
        const m = 0.9856 * t - 3.289;
        let l = m + 1.916 * Math.sin(m * Math.PI / 180) + 0.020 * Math.sin(2 * m * Math.PI / 180) + 282.634;
        l = (l % 360 + 360) % 360;
        let ra = Math.atan(0.91764 * Math.tan(l * Math.PI / 180)) * 180 / Math.PI;
        ra = (ra % 360 + 360) % 360;
        ra += Math.floor(l / 90) * 90 - Math.floor(ra / 90) * 90;
        ra /= 15;
        const sinDec = 0.39782 * Math.sin(l * Math.PI / 180);
        const cosDec = Math.cos(Math.asin(sinDec));
        const cosH = (Math.cos(90.833 * Math.PI / 180) - sinDec * Math.sin(latitude * Math.PI / 180)) / (cosDec * Math.cos(latitude * Math.PI / 180));
        if (cosH > 1 || cosH < -1) return null;
        const h = (sunrise ? 360 - Math.acos(cosH) * 180 / Math.PI : Math.acos(cosH) * 180 / Math.PI) / 15;
        const localMean = h + ra - 0.06571 * t - 6.622;
        let utcHour = (localMean - lngHour) % 24;
        if (utcHour < 0) utcHour += 24;
        return new Date(Date.UTC(day.getUTCFullYear(),day.getUTCMonth(),day.getUTCDate()) + utcHour * 3600000);
    }
    function timeLabel(date) {
        if (!date) return 'POLAR';
        try { return new Intl.DateTimeFormat('en-GB',{timeZone:zone,hour:'2-digit',minute:'2-digit',hour12:false}).format(date); }
        catch { return date.toISOString().slice(11,16) + ' UTC'; }
    }
    if (validLocation) {
        $('mthSunrise').textContent = astronomySnapshot.sunrise || 'POLAR';
        $('mthSunset').textContent = astronomySnapshot.sunset || 'POLAR';
        $('mthSolarNoon').textContent = astronomySnapshot.solarNoon || 'POLAR';
        const daylightMinutes = Number(astronomySnapshot.daylightMinutes);
        $('mthDaylight').textContent = Number.isFinite(daylightMinutes)
            ? Math.floor(daylightMinutes / 60) + 'H ' + String(daylightMinutes % 60).padStart(2,'0') + 'M'
            : 'POLAR DAY/NIGHT';
        const marker = root.querySelector('.mth-location-marker');
        if (marker) {
            marker.style.left = (50 + (lon / 180) * 40).toFixed(2) + '%';
            marker.style.top = (50 - (lat / 90) * 40).toFixed(2) + '%';
            marker.setAttribute('aria-label','Selected location: ' + (root.dataset.locationName || 'GaugeIQ location') + ' (' + lat.toFixed(2) + ', ' + lon.toFixed(2) + ')');
        }
    } else {
        ['mthSunrise','mthSolarNoon','mthSunset','mthDaylight'].forEach(id => $(id).textContent = 'LOCATION NEEDED');
    }

    // Low-precision lunar orbital elements (Meeus/Schlyter-style) and
    // Greenwich mean sidereal time keep the Earth, Moon and location on one clock.
    const rad = Math.PI / 180;
    const norm360 = value => (value % 360 + 360) % 360;
    const orbitalElements = date => {
        if (Math.abs(date.getTime() - now.getTime()) < 1000) {
            return {...serverSnapshot.astronomy.moon, distanceKm: Number(serverSnapshot.astronomy.moonDistanceKm), eclipticLatitude: 0};
        }
        const d = (date.getTime() - Date.UTC(2000,0,0,0,0,0)) / 86400000;
        const N = norm360(125.1228 - 0.0529538083 * d);
        const inclination = 5.1454;
        const w = norm360(318.0634 + 0.1643573223 * d);
        const a = 60.2666;
        const e = 0.0549;
        const M = norm360(115.3654 + 13.0649929509 * d);
        const E = M + (180 / Math.PI) * e * Math.sin(M * rad) * (1 + e * Math.cos(M * rad));
        const xv = a * (Math.cos(E * rad) - e);
        const yv = a * Math.sqrt(1 - e * e) * Math.sin(E * rad);
        const v = Math.atan2(yv, xv) / rad;
        const r = Math.sqrt(xv*xv + yv*yv);
        const xh = r * (Math.cos(N*rad)*Math.cos((v+w)*rad) - Math.sin(N*rad)*Math.sin((v+w)*rad)*Math.cos(inclination*rad));
        const yh = r * (Math.sin(N*rad)*Math.cos((v+w)*rad) + Math.cos(N*rad)*Math.sin((v+w)*rad)*Math.cos(inclination*rad));
        const zh = r * Math.sin((v+w)*rad) * Math.sin(inclination*rad);
        const eclLon = norm360(Math.atan2(yh,xh) / rad);
        const eclLat = Math.atan2(zh,Math.sqrt(xh*xh+yh*yh)) / rad;
        const obliq = 23.4393 - 3.563e-7 * d;
        const xe = xh;
        const ye = yh * Math.cos(obliq*rad) - zh * Math.sin(obliq*rad);
        const ze = yh * Math.sin(obliq*rad) + zh * Math.cos(obliq*rad);
        const ra = norm360(Math.atan2(ye,xe) / rad);
        const dec = Math.atan2(ze,Math.sqrt(xe*xe+ye*ye)) / rad;
        return {ra,dec,distanceKm:r*6378.14,eclipticLongitude:eclLon,eclipticLatitude:eclLat};
    };
    const solarCoordinates = date => {
        if (Math.abs(date.getTime() - now.getTime()) < 1000) return serverSnapshot.astronomy.sun;
        // Apparent geocentric Sun coordinates (Meeus/NOAA low-order series).
        // The previous mean-longitude-only approximation omitted the equation
        // of centre and could place the terminator noticeably out of sync.
        const jd = date.getTime() / 86400000 + 2440587.5;
        const T = (jd - 2451545.0) / 36525;
        const T2 = T * T;
        const T3 = T2 * T;
        const meanLongitude = norm360(280.46646 + T * (36000.76983 + 0.0003032 * T));
        const meanAnomaly = norm360(357.52911 + T * (35999.05029 - 0.0001537 * T));
        const anomaly = meanAnomaly * rad;
        const equationOfCentre =
            (1.914602 - T * (0.004817 + 0.000014 * T)) * Math.sin(anomaly) +
            (0.019993 - 0.000101 * T) * Math.sin(2 * anomaly) +
            0.000289 * Math.sin(3 * anomaly);
        const omega = (125.04 - 1934.136 * T) * rad;
        const apparentLongitude = meanLongitude + equationOfCentre -
            0.00569 - 0.00478 * Math.sin(omega);
        const meanObliquity = 23.439291 -
            0.0130042 * T - 0.000000164 * T2 + 0.000000504 * T3;
        const trueObliquity = meanObliquity + 0.00256 * Math.cos(omega);
        const lambda = apparentLongitude * rad;
        const epsilon = trueObliquity * rad;
        const x = Math.cos(lambda);
        const y = Math.cos(epsilon) * Math.sin(lambda);
        const z = Math.sin(epsilon) * Math.sin(lambda);
        return {
            ra: norm360(Math.atan2(y, x) / rad),
            dec: Math.atan2(z, Math.hypot(x, y)) / rad,
            longitude: norm360(apparentLongitude)
        };
    };
    const gmstDegrees = date => {
        if (Math.abs(date.getTime() - now.getTime()) < 1000) return serverSnapshot.astronomy.gmst;
        const jd = date.getTime()/86400000 + 2440587.5;
        const T = (jd - 2451545.0)/36525;
        return norm360(280.46061837 + 360.98564736629*(jd-2451545) + 0.000387933*T*T - T*T*T/38710000);
    };
    if (validLocation) {
        // Position angle of the lunar north pole, corrected by the local
        // parallactic angle. This gives the disk's actual apparent rotation
        // for the configured latitude, longitude and current observation time.
        const moon = orbitalElements(now);
        const phi = lat * rad;
        const dec = moon.dec * rad;
        const hourAngle = ((gmstDegrees(now) + lon - moon.ra + 540) % 360 - 180) * rad;
        const parallactic = Math.atan2(
            Math.sin(hourAngle),
            Math.tan(phi) * Math.cos(dec) - Math.sin(dec) * Math.cos(hourAngle)
        );
        const poleRa = 269.9949 * rad;
        const poleDec = 66.5392 * rad;
        const deltaRa = poleRa - moon.ra * rad;
        const polePositionAngle = Math.atan2(
            Math.cos(poleDec) * Math.sin(deltaRa),
            Math.sin(poleDec) * Math.cos(dec)
                - Math.cos(poleDec) * Math.sin(dec) * Math.cos(deltaRa)
        );
        lunarSurfaceRotation = polePositionAngle - parallactic;
    }
    const orbitMoon = $('mthOrbitMoon');
    const globe = root.querySelector('.mth-real-earth');
    const locationMarker = $('mthLocationMarker');
    const timeScrubber = $('mthTimeScrubber');
    const trackerDisplay = root.querySelector('.mth-tracker-display');
    const trackerSize = () => trackerDisplay ? Math.min(trackerDisplay.clientWidth,520) : 340;

    // WebGL 3D tracker: Earth is the origin; the camera sits above the selected
    // location. Sun and Moon are positioned from their calculated equatorial
    // coordinates, then projected into this local viewpoint.
    const trackerCanvas = $('mthTracker3D');
    let trackerGL = null;
    let trackerProgram = null;
    let trackerSphere = null;
    let trackerUniforms = null;
    let trackerEarthTexture = null;
    let trackerEarthTextureReady = false;
    let trackerMoonTexture = null;
    let trackerMoonTextureReady = false;
    let trackerRenderDate = trackerNow;
    function loadTrackerEarthTexture(gl,texture) {
        const image=new Image();
        // Load through GaugeIQ's same-origin cached proxy so iOS/PWA does not
        // depend on NASA's cross-origin image headers at runtime.
        image.onload=()=>{
            if(trackerGL!==gl||!texture) return;
            try {
                const canvas=document.createElement('canvas');
                canvas.width=2048;canvas.height=1024;
                const ctx=canvas.getContext('2d',{alpha:false});
                ctx.drawImage(image,0,0,canvas.width,canvas.height);
                // The Sun uses texture unit 1; explicitly upload Earth to unit 0.
                gl.activeTexture(gl.TEXTURE0);
                gl.bindTexture(gl.TEXTURE_2D,texture);
                gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,true);
                gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,gl.RGBA,gl.UNSIGNED_BYTE,canvas);
                gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,false);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_WRAP_S,gl.REPEAT);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_WRAP_T,gl.CLAMP_TO_EDGE);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,gl.LINEAR_MIPMAP_LINEAR);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MAG_FILTER,gl.LINEAR);
                gl.generateMipmap(gl.TEXTURE_2D);
                trackerEarthTextureReady=true;
                updateEarthMoonTracker(trackerRenderDate);
            } catch(error) { console.warn('GaugeIQ Earth texture could not be applied',error); }
        };
        image.onerror=()=>console.warn('GaugeIQ NASA Blue Marble texture could not be loaded');
        image.src='/earth-texture.php?v=1';
    }
    function loadTrackerMoonTexture(gl,texture) {
        const image=new Image();
        image.onload=()=>{
            if(trackerGL!==gl||!texture) return;
            try {
                gl.activeTexture(gl.TEXTURE2); gl.bindTexture(gl.TEXTURE_2D,texture);
                gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,true);
                gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,gl.RGBA,gl.UNSIGNED_BYTE,image);
                gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,false);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_WRAP_S,gl.REPEAT);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_WRAP_T,gl.CLAMP_TO_EDGE);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,gl.LINEAR_MIPMAP_LINEAR);
                gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MAG_FILTER,gl.LINEAR);
                gl.generateMipmap(gl.TEXTURE_2D);
                trackerMoonTextureReady=true; gl.activeTexture(gl.TEXTURE0);
                updateEarthMoonTracker(trackerRenderDate);
            } catch(error) { console.warn('GaugeIQ NASA LRO Moon texture could not be applied',error); }
        };
        image.onerror=()=>console.warn('GaugeIQ NASA LRO Moon texture could not be loaded');
        image.src='/assets/moon-lroc-2k.jpg';
    }
    function initTracker3D() {
        if (!trackerCanvas || trackerGL) return !!trackerGL;
        const gl = trackerCanvas.getContext('webgl', {alpha:true,antialias:true,premultipliedAlpha:false});
        if (!gl) return false;
        const vertex = `
            attribute vec3 a_position;
            attribute vec2 a_uv;
            uniform vec3 u_center;
            uniform float u_radius;
            uniform vec3 u_right;
            uniform vec3 u_up;
            uniform vec3 u_forward;
            uniform float u_aspect;
            varying vec3 v_normal;
            varying vec2 v_uv;
            void main() {
                vec3 world = u_center + a_position * u_radius;
                vec3 view = vec3(dot(world,u_right),dot(world,u_up),dot(world,u_forward));
                float depth = max(0.25, 4.8 - view.z);
                float focal = 1.72;
                // Perspective-correct depth is essential: z=0 placed every
                // sphere on the same depth plane, hiding bodies drawn later.
                float clipZ = depth * 1.004008 - 0.200401;
                gl_Position = vec4(view.x*focal/u_aspect, view.y*focal, clipZ, depth);
                v_normal = a_position;
                v_uv=a_uv;
            }`;
        const fragment = `
            precision mediump float;
            varying vec3 v_normal;
            varying vec2 v_uv;
            uniform vec3 u_light;
            uniform float u_kind;
            uniform vec3 u_viewForward;
            uniform sampler2D u_earthTexture;
            uniform float u_earthTextureReady;
            uniform sampler2D u_moonTexture;
            uniform float u_moonTextureReady;
            float hash21(vec2 p) {
                p=fract(p*vec2(123.34,456.21));
                p+=dot(p,p+45.32);
                return fract(p.x*p.y);
            }
            float lunarRelief(vec3 p) {
                vec2 uv=vec2(atan(p.y,p.x),asin(clamp(p.z,-1.0,1.0)));
                float relief=0.0;
                for(int i=0;i<3;i++) {
                    float scale=5.0+float(i)*7.0;
                    vec2 cell=floor(uv*scale);
                    vec2 local=fract(uv*scale)-0.5;
                    float rnd=hash21(cell+float(i)*19.7);
                    vec2 offset=(vec2(hash21(cell+3.1),hash21(cell+8.7))-0.5)*0.55;
                    float radius=mix(0.10,0.34,rnd);
                    float d=length(local-offset);
                    float rim=1.0-smoothstep(radius-0.035,radius+0.018,d);
                    float bowl=1.0-smoothstep(radius*0.48,radius*0.88,d);
                    relief+=rim*0.20-bowl*0.17;
                }
                float maria=sin(uv.x*3.2+sin(uv.y*4.1))*sin(uv.y*5.3)*0.055;
                return relief+maria;
            }
            void main() {
                vec3 n=normalize(v_normal);
                float diffuse=max(0.0,dot(n,normalize(u_light)));
                float limb=0.72+0.28*max(0.0,dot(n,normalize(u_viewForward)));
                vec3 color;
                if(u_kind<0.5) {
                    // Never substitute an artificial geometric pattern for
                    // the NASA map. If the image is unavailable, show a clean
                    // ocean-blue globe while the loader reports the failure.
                    vec3 fallback=vec3(0.012,0.075,0.16);
                    vec3 surface=texture2D(u_earthTexture,v_uv).rgb;
                    color=mix(fallback,surface,u_earthTextureReady);
                    float dayLight=0.12+0.98*diffuse;
                    color*=dayLight*limb*1.12;
                } else if(u_kind<1.5) {
                    vec3 lunarFallback=vec3(0.48,0.48,0.46);
                    vec3 lunarSurface=texture2D(u_moonTexture,v_uv).rgb;
                    color=mix(lunarFallback,lunarSurface,u_moonTextureReady)*(0.025+0.975*diffuse)*limb;
                } else {
                    color=vec3(1.0,0.72,0.28)*1.35;
                }
                gl_FragColor=vec4(color,1.0);
            }`;
        const compile=(type,source)=>{const sh=gl.createShader(type);gl.shaderSource(sh,source);gl.compileShader(sh);if(!gl.getShaderParameter(sh,gl.COMPILE_STATUS))throw new Error(gl.getShaderInfoLog(sh));return sh;};
        const program=gl.createProgram();
        gl.attachShader(program,compile(gl.VERTEX_SHADER,vertex));
        gl.attachShader(program,compile(gl.FRAGMENT_SHADER,fragment));
        gl.linkProgram(program);
        if(!gl.getProgramParameter(program,gl.LINK_STATUS))throw new Error(gl.getProgramInfoLog(program));
        gl.useProgram(program);
        const positions=[],uvs=[],indices=[],latitudes=56,longitudes=80;
        for(let y=0;y<=latitudes;y++){const theta=y*Math.PI/latitudes;for(let x=0;x<=longitudes;x++){const phi=x*2*Math.PI/longitudes;positions.push(Math.sin(theta)*Math.cos(phi),Math.sin(theta)*Math.sin(phi),Math.cos(theta));uvs.push(0.5+x/longitudes,1-y/latitudes);}}
        // Counter-clockwise outward-facing triangles. The old winding
        // pointed inward, so BACK-face culling discarded the visible globe.
        for(let y=0;y<latitudes;y++)for(let x=0;x<longitudes;x++){const a=y*(longitudes+1)+x,b=a+longitudes+1;indices.push(a,b,a+1,b,b+1,a+1);}
        const vertexBuffer=gl.createBuffer();gl.bindBuffer(gl.ARRAY_BUFFER,vertexBuffer);gl.bufferData(gl.ARRAY_BUFFER,new Float32Array(positions),gl.STATIC_DRAW);
        const uvBuffer=gl.createBuffer();gl.bindBuffer(gl.ARRAY_BUFFER,uvBuffer);gl.bufferData(gl.ARRAY_BUFFER,new Float32Array(uvs),gl.STATIC_DRAW);
        const uvLocation=gl.getAttribLocation(program,'a_uv');gl.enableVertexAttribArray(uvLocation);gl.vertexAttribPointer(uvLocation,2,gl.FLOAT,false,0,0);
        const indexBuffer=gl.createBuffer();gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER,indexBuffer);gl.bufferData(gl.ELEMENT_ARRAY_BUFFER,new Uint16Array(indices),gl.STATIC_DRAW);
        trackerGL=gl;trackerProgram=program;trackerSphere={vertexBuffer,uvBuffer,indexBuffer,count:indices.length};
        trackerEarthTexture=gl.createTexture();
        gl.activeTexture(gl.TEXTURE0);
        gl.bindTexture(gl.TEXTURE_2D,trackerEarthTexture);
        gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,new Uint8Array([8,35,65,255]));
        gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MAG_FILTER,gl.LINEAR);
        gl.uniform1i(gl.getUniformLocation(program,'u_earthTexture'),0);
        gl.uniform1f(gl.getUniformLocation(program,'u_earthTextureReady'),0);
        loadTrackerEarthTexture(gl,trackerEarthTexture);
        trackerMoonTexture=gl.createTexture();gl.activeTexture(gl.TEXTURE2);gl.bindTexture(gl.TEXTURE_2D,trackerMoonTexture);
        gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,new Uint8Array([120,120,116,255]));
        gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,gl.LINEAR);gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MAG_FILTER,gl.LINEAR);
        gl.uniform1i(gl.getUniformLocation(program,'u_moonTexture'),2);gl.uniform1f(gl.getUniformLocation(program,'u_moonTextureReady'),0);
        loadTrackerMoonTexture(gl,trackerMoonTexture);
        trackerUniforms={position:gl.getAttribLocation(program,'a_position'),earthTexture:gl.getUniformLocation(program,'u_earthTexture'),earthTextureReady:gl.getUniformLocation(program,'u_earthTextureReady'),moonTexture:gl.getUniformLocation(program,'u_moonTexture'),moonTextureReady:gl.getUniformLocation(program,'u_moonTextureReady'),viewForward:gl.getUniformLocation(program,'u_viewForward'),center:gl.getUniformLocation(program,'u_center'),radius:gl.getUniformLocation(program,'u_radius'),right:gl.getUniformLocation(program,'u_right'),up:gl.getUniformLocation(program,'u_up'),forward:gl.getUniformLocation(program,'u_forward'),aspect:gl.getUniformLocation(program,'u_aspect'),light:gl.getUniformLocation(program,'u_light'),kind:gl.getUniformLocation(program,'u_kind')};
        return true;
    }
    function drawTrackerSphere(center,radius,kind,light,right,up,forward,aspect) {
        const gl=trackerGL,u=trackerUniforms;
        gl.uniform3fv(u.center,center);gl.uniform1f(u.radius,radius);gl.uniform1f(u.kind,kind);
        gl.uniform3fv(u.light,light);gl.uniform3fv(u.viewForward,forward);gl.uniform3fv(u.right,right);gl.uniform3fv(u.up,up);gl.uniform3fv(u.forward,forward);gl.uniform1f(u.aspect,aspect);
        gl.drawElements(gl.TRIANGLES,trackerSphere.count,gl.UNSIGNED_SHORT,0);
    }
    let trackerOrbitProgram=null;
    let trackerOrbitBuffer=null;
    let trackerOrbitLocations=null;
    function drawTrackerOrbit(date,gmst,right,up,forward,aspect) {
        const gl=trackerGL;
        if(!gl) return;
        if(!trackerOrbitProgram) {
            const vs=`
                attribute vec3 a_position;
                uniform vec3 u_right,u_up,u_forward;
                uniform float u_aspect;
                void main(){
                    vec3 v=vec3(dot(a_position,u_right),dot(a_position,u_up),dot(a_position,u_forward));
                    float d=max(0.25,4.8-v.z);
                    gl_Position=vec4(v.x*1.72/u_aspect,v.y*1.72,d*1.004008-0.200401,d);
                    gl_PointSize=2.0;
                }`;
            const fs=`precision mediump float; void main(){vec2 p=gl_PointCoord-vec2(0.5);if(dot(p,p)>0.25)discard;gl_FragColor=vec4(0.30,0.82,1.0,0.95);}`;
            const compile=(type,src)=>{const sh=gl.createShader(type);gl.shaderSource(sh,src);gl.compileShader(sh);if(!gl.getShaderParameter(sh,gl.COMPILE_STATUS))throw new Error(gl.getShaderInfoLog(sh));return sh;};
            try {
                const p=gl.createProgram();gl.attachShader(p,compile(gl.VERTEX_SHADER,vs));gl.attachShader(p,compile(gl.FRAGMENT_SHADER,fs));gl.linkProgram(p);
                if(!gl.getProgramParameter(p,gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(p));
                trackerOrbitProgram=p;trackerOrbitBuffer=gl.createBuffer();
                trackerOrbitLocations={pos:gl.getAttribLocation(p,'a_position'),right:gl.getUniformLocation(p,'u_right'),up:gl.getUniformLocation(p,'u_up'),forward:gl.getUniformLocation(p,'u_forward'),aspect:gl.getUniformLocation(p,'u_aspect')};
            } catch(e) { trackerOrbitProgram=null; return; }
        }
        const samples=720,period=27.321661*86400000,points=[];
        // Anchor the guide to the server snapshot time, not the timeline slider.
        // This keeps the dotted orbital path stationary while the Moon advances
        // along it as the selected time changes.
        const guideAnchor=trackerNow;
        const guideGmst=gmstDegrees(guideAnchor);
        for(let i=0;i<=samples;i++) {
            const t=new Date(guideAnchor.getTime()+(i/samples-0.5)*period);
            const m=i===samples/2?orbitalElements(guideAnchor):orbitalElements(t);
            // Convert every orbital sample with the same fixed sidereal reference.
            // The guide must not inherit the selected timeline's changing GMST.
            const d=[Math.cos(m.dec*rad)*Math.cos((m.ra-guideGmst)*rad),Math.cos(m.dec*rad)*Math.sin((m.ra-guideGmst)*rad),Math.sin(m.dec*rad)];
            // Preserve the actual 3D orbital plane. Flattening altitude and rebuilding
            // points from azimuth bends the path and makes it unlike the Moon's orbit.
            points.push([d[0]*2.35,d[1]*2.35,d[2]*2.35]);
        }
        const vertices=[];
        // Draw small, evenly spaced points along the single sampled lunar orbit.
        for(let i=0;i<=samples;i+=10) vertices.push(...points[i]);
        gl.useProgram(trackerOrbitProgram);gl.bindBuffer(gl.ARRAY_BUFFER,trackerOrbitBuffer);gl.bufferData(gl.ARRAY_BUFFER,new Float32Array(vertices),gl.DYNAMIC_DRAW);
        gl.enableVertexAttribArray(trackerOrbitLocations.pos);gl.vertexAttribPointer(trackerOrbitLocations.pos,3,gl.FLOAT,false,0,0);
        gl.uniform3fv(trackerOrbitLocations.right,right);gl.uniform3fv(trackerOrbitLocations.up,up);gl.uniform3fv(trackerOrbitLocations.forward,forward);gl.uniform1f(trackerOrbitLocations.aspect,aspect);
        gl.depthMask(false);gl.enable(gl.BLEND);gl.blendFunc(gl.SRC_ALPHA,gl.ONE_MINUS_SRC_ALPHA);gl.drawArrays(gl.POINTS,0,vertices.length/3);gl.depthMask(true);gl.disable(gl.BLEND);
        gl.useProgram(trackerProgram);
        gl.bindBuffer(gl.ARRAY_BUFFER,trackerSphere.vertexBuffer);gl.enableVertexAttribArray(trackerUniforms.position);gl.vertexAttribPointer(trackerUniforms.position,3,gl.FLOAT,false,0,0);
        const uv=gl.getAttribLocation(trackerProgram,'a_uv');gl.bindBuffer(gl.ARRAY_BUFFER,trackerSphere.uvBuffer);gl.enableVertexAttribArray(uv);gl.vertexAttribPointer(uv,2,gl.FLOAT,false,0,0);
        gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER,trackerSphere.indexBuffer);
    }
    function renderTracker3D(date,moonPosition,sunPosition,gmst) {
        if(!trackerCanvas) return;
        if(!initTracker3D()) {
            trackerCanvas.dataset.renderState='webgl-unavailable';
            const state=$('mthOrbitState');
            if(state) state.textContent='3D RENDERER UNAVAILABLE';
            return;
        }
        trackerCanvas.dataset.renderState='webgl-active';
        const width=Math.max(1,trackerCanvas.clientWidth),height=Math.max(1,trackerCanvas.clientHeight),dpr=Math.min(2,window.devicePixelRatio||1);
        const pixelWidth=Math.round(width*dpr),pixelHeight=Math.round(height*dpr);
        if(trackerCanvas.width!==pixelWidth||trackerCanvas.height!==pixelHeight){trackerCanvas.width=pixelWidth;trackerCanvas.height=pixelHeight;}
        const gl=trackerGL;gl.viewport(0,0,pixelWidth,pixelHeight);gl.clearColor(0.012,0.035,0.065,0);gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT);gl.enable(gl.DEPTH_TEST);gl.enable(gl.CULL_FACE);gl.useProgram(trackerProgram);
        gl.bindBuffer(gl.ARRAY_BUFFER,trackerSphere.vertexBuffer);gl.enableVertexAttribArray(trackerUniforms.position);gl.vertexAttribPointer(trackerUniforms.position,3,gl.FLOAT,false,0,0);
        const uvLocation=gl.getAttribLocation(trackerProgram,'a_uv');gl.bindBuffer(gl.ARRAY_BUFFER,trackerSphere.uvBuffer);gl.enableVertexAttribArray(uvLocation);gl.vertexAttribPointer(uvLocation,2,gl.FLOAT,false,0,0);
        gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER,trackerSphere.indexBuffer);
        const latRad=lat*rad,observerLon=lon*rad;
        const forward=[Math.cos(latRad)*Math.cos(observerLon),Math.cos(latRad)*Math.sin(observerLon),Math.sin(latRad)];
        let right=[-Math.sin(observerLon),Math.cos(observerLon),0];
        const up=[-Math.sin(latRad)*Math.cos(observerLon),-Math.sin(latRad)*Math.sin(observerLon),Math.cos(latRad)];
        const celestial=(ra,dec)=>[Math.cos(dec*rad)*Math.cos(ra*rad),Math.cos(dec*rad)*Math.sin(ra*rad),Math.sin(dec*rad)];
        // The observer and globe use Earth-fixed axes, so apply GMST to both
        // celestial bodies before projecting them into the local view.
        const moonDir=celestial(moonPosition.ra-gmst,moonPosition.dec),sunDir=celestial(sunPosition.ra-gmst,sunPosition.dec);
        const aspect=pixelWidth/pixelHeight;
        gl.activeTexture(gl.TEXTURE0);
        gl.bindTexture(gl.TEXTURE_2D,trackerEarthTexture);
        gl.uniform1i(trackerUniforms.earthTexture,0);
        gl.uniform1f(trackerUniforms.earthTextureReady,trackerEarthTextureReady?1:0);
        gl.disable(gl.BLEND);
        drawTrackerSphere([0,0,0],1.18,0,sunDir,right,up,forward,aspect);
        // The gold marker is the observer's location on the near-side surface.
        gl.enable(gl.BLEND);gl.blendFunc(gl.SRC_ALPHA,gl.ONE_MINUS_SRC_ALPHA);
        drawTrackerSphere(forward.map(v=>v*1.192),0.025,3,sunDir,right,up,forward,aspect);
        // Plot Sun and Moon on the observer's local sky dome. Their positions
        // use true altitude/azimuth for this latitude, longitude and timestamp.
        // This avoids placing the midday Sun behind the Earth when viewed from
        // the selected location, while Earth shading still uses the real Sun vector.
        const skyPosition=(direction)=>{
            const east=direction[0]*right[0]+direction[1]*right[1]+direction[2]*right[2];
            const north=direction[0]*up[0]+direction[1]*up[1]+direction[2]*up[2];
            const altitude=Math.asin(Math.max(-1,Math.min(1,direction[0]*forward[0]+direction[1]*forward[1]+direction[2]*forward[2])));
            const horizontal=Math.cos(altitude);
            const azimuth=Math.atan2(east,north);
            return {azimuth,altitude:altitude*180/Math.PI};
        };
        // Position the Moon on the exact same fixed 3D orbital plane as the
        // dotted guide. Do not flatten it into local azimuth/elevation: that
        // made the Moon travel horizontally while its true orbit was slanted.
        const guideGmst=gmstDegrees(trackerNow);
        // Exaggerate only the Moon's rendered travel along the fixed guide so
        // its movement is perceptible in the short interactive timeline. The
        // selected date, real orbital position, distance and readouts remain
        // calculated from the unmodified timestamp.
        const visualMotionMultiplier=30;
        const visualDate=new Date(trackerNow.getTime()+(date.getTime()-trackerNow.getTime())*visualMotionMultiplier);
        const visualMoonPosition=orbitalElements(visualDate);
        const moonGuideDirection=celestial(visualMoonPosition.ra-guideGmst,visualMoonPosition.dec);
        const orbitRadius=2.35;
        const moonCenter=moonGuideDirection.map(value=>value*orbitRadius);
        const moonDepth=moonCenter[0]*forward[0]+moonCenter[1]*forward[1]+moonCenter[2]*forward[2];
        // Draw the orbit by sampling the exact same lunar position calculation used by the Moon.
        const orbitSvg=root.querySelector('.mth-lunar-orbit-guide');
        if(orbitSvg) orbitSvg.style.display='none';
        drawTrackerOrbit(date,gmst,right,up,forward,aspect);
        // Keep both bodies rendered at their calculated azimuth/elevation angles,
        // including when they are below the local horizon. The sky-dome projection
        // is independent of whether the observer can currently see them outdoors.
        const moonToSun=[sunDir[0]-moonDir[0],sunDir[1]-moonDir[1],sunDir[2]-moonDir[2]];
        const moonToSunLength=Math.hypot(moonToSun[0],moonToSun[1],moonToSun[2])||1;
        const moonLight=moonToSun.map(v=>v/moonToSunLength);
        gl.activeTexture(gl.TEXTURE2);gl.bindTexture(gl.TEXTURE_2D,trackerMoonTexture);
        gl.uniform1i(trackerUniforms.moonTexture,2);gl.uniform1f(trackerUniforms.moonTextureReady,trackerMoonTextureReady?1:0);
        // Scale by actual view depth: near-side Moon is larger, far-side
        // Moon is smaller and is correctly depth-occluded by Earth's globe.
        const perspectiveRadius=0.135*(2.8/Math.max(1.9,3.4-moonDepth));
        drawTrackerSphere(moonCenter,perspectiveRadius,1,moonLight,right,up,forward,aspect);
        // The Sun remains the directional light source for Earth and Moon,
        // but its separate visible sphere is intentionally omitted.
        gl.activeTexture(gl.TEXTURE0);
        gl.disable(gl.BLEND);
    }

    function updateEarthMoonTracker(date) {
        trackerRenderDate = date;
        // Section 04 renders on its own canvas; obsolete DOM globe elements
        // must not prevent the current WebGL tracker from updating.
        if (!date) return;
        const moonPosition = orbitalElements(date);
        const sunPosition = solarCoordinates(date);
        const gmst = gmstDegrees(date);
        renderTracker3D(date,moonPosition,sunPosition,gmst);
        const moonHourAngle = (moonPosition.ra - gmst) * rad;
        const moonX = Math.sin(moonHourAngle) * Math.cos(moonPosition.dec*rad);
        const moonY = -Math.sin(moonPosition.dec*rad);
        const moonZ = Math.cos(moonHourAngle) * Math.cos(moonPosition.dec*rad);
        const legacyOrbitRadius = 124;
        const moonScreenAngle = Math.atan2(moonY,moonX);
        if (orbitMoon) {
            orbitMoon.style.left = (130 + Math.cos(moonScreenAngle) * legacyOrbitRadius - 15) + 'px';
            orbitMoon.style.top = (130 + Math.sin(moonScreenAngle) * legacyOrbitRadius - 15) + 'px';
            orbitMoon.style.transform = 'none';
            orbitMoon.style.opacity = moonZ < -0.1 ? '.62' : '1';
        }
        const phaseAngle = Math.acos(Math.max(-1,Math.min(1,
            Math.sin(moonPosition.dec*rad)*Math.sin(sunPosition.dec*rad) +
            Math.cos(moonPosition.dec*rad)*Math.cos(sunPosition.dec*rad)*Math.cos((moonPosition.ra-sunPosition.ra)*rad)
        )));
        const lit = (1 + Math.cos(Math.PI - phaseAngle))/2;
        if (orbitMoon) orbitMoon.style.setProperty('--mth-moon-lit',String(lit));
        // The Sun is a fixed external light source in this diagram. Only
        // Earth's surface rotates and the Moon moves along its orbit.
        const axis = root.querySelector('.mth-tidal-axis');
        if (axis) axis.style.transform = 'translate(-50%,-50%) rotate(' + (Math.atan2(moonY,moonX)*180/Math.PI) + 'deg)';
        if (locationMarker && validLocation) {
            // Keep the legacy overlay aligned with the same fixed, location-centred
            // view as the 3D globe. The WebGL surface marker is the authoritative pin.
            const markerX = 0;
            const markerY = 0;
            const markerZ = 1;
            const globeRadiusPercent = 46;
            locationMarker.style.left = (50 + markerX*globeRadiusPercent) + '%';
            locationMarker.style.top = (50 + markerY*globeRadiusPercent) + '%';
            locationMarker.style.opacity = markerZ > 0 ? '1' : '.22';
            locationMarker.style.zIndex = markerZ > 0 ? '5' : '0';
            locationMarker.title = (root.dataset.locationName || 'Selected location') + (markerZ > 0 ? ' · visible hemisphere' : ' · far side of Earth');
        }
        $('mthOrbitDistance').textContent = Math.round(moonPosition.distanceKm).toLocaleString() + ' KM';
        $('mthOrbitPosition').textContent = norm360(moonPosition.eclipticLongitude).toFixed(1) + '° ECL.';
        const hourOffset = (date.getTime()-trackerNow.getTime())/3600000;
        $('mthOrbitTime').textContent = Math.abs(hourOffset)<0.01 ? 'NOW · ' + timeLabel(date) : (hourOffset>0?'+':'') + hourOffset.toFixed(2) + ' H · ' + timeLabel(date);
        $('mthOrbitState').textContent = 'CALCULATED';
        if (globe) {
            // Earth is fixed in the selected observer's local frame.
            globe.style.setProperty('--mth-earth-turn','0deg');
            globe.style.backgroundPosition = 'center center';
            globe.setAttribute('aria-label','Earth fixed to the selected location. Moon range ' + Math.round(moonPosition.distanceKm).toLocaleString() + ' kilometres.');
        }
    }
    if (timeScrubber) {
        timeScrubber.addEventListener('input',() => {
            const previewDate = new Date(trackerNow.getTime() + Number(timeScrubber.value)*3600000);
            updateEarthMoonTracker(previewDate);
        });
    }
    updateEarthMoonTracker(trackerNow);
    // Keep NOW aligned with the real clock when the timeline is at its live position.
    setInterval(() => {
        if (!timeScrubber || Number(timeScrubber.value) === 0) {
            trackerNow = new Date();
            updateEarthMoonTracker(trackerNow);
        }
    }, 30000);

    // The Moon card can be restored in its minimised state from localStorage.
    // In that case the WebGL canvas initially measures 0×0; its first render
    // is effectively blank. Redraw when the tracker becomes visible/resizes,
    // using the current timeline position so the slider is not needed to wake it.
    if (trackerDisplay && typeof ResizeObserver !== 'undefined') {
        let trackerResizeFrame = 0;
        let lastTrackerSize = '';
        const trackerResizeObserver = new ResizeObserver(() => {
            const width = trackerCanvas ? trackerCanvas.clientWidth : 0;
            const height = trackerCanvas ? trackerCanvas.clientHeight : 0;
            if (width < 2 || height < 2) return;
            const sizeKey = width + 'x' + height;
            if (sizeKey === lastTrackerSize) return;
            lastTrackerSize = sizeKey;
            if (trackerResizeFrame) cancelAnimationFrame(trackerResizeFrame);
            trackerResizeFrame = requestAnimationFrame(() => {
                trackerResizeFrame = 0;
                updateEarthMoonTracker(trackerRenderDate || trackerNow);
            });
        });
        trackerResizeObserver.observe(trackerDisplay);
    } else {
        window.addEventListener('resize', () => {
            if (trackerCanvas && trackerCanvas.clientWidth > 1 && trackerCanvas.clientHeight > 1) {
                updateEarthMoonTracker(trackerRenderDate || trackerNow);
            }
        }, { passive: true });
    }

    async function readTideSnapshotPayload(mode) {
        const payload = mode === 'extremes'
            ? serverSnapshot.tides.extremes
            : serverSnapshot.tides.timeline;
        if (!payload || typeof payload !== 'object') {
            throw new Error(serverSnapshot.tides.error || 'The hourly cron did not produce a usable tide ' + mode + ' prediction.');
        }
        return payload;
    }
    function tideLocalTime(timestamp, includeDay = true) {
        return new Intl.DateTimeFormat(undefined,{
            timeZone:zone,
            ...(includeDay ? {weekday:'short'} : {}),
            hour:'2-digit',minute:'2-digit',hour12:false
        }).format(new Date(timestamp));
    }
    function setGraphUnavailable(messageText) {
        tideLog('GRAPH UNAVAILABLE', messageText);
        const graph = $('mthTideGraph');
        const messageNode = $('mthGraphMessage');
        if (graph) graph.hidden = true;
        if (messageNode) {
            messageNode.hidden = false;
            messageNode.textContent = messageText;
        }
        const state = $('mthGraphState');
        if (state) {
            state.textContent = 'PREDICTION UNAVAILABLE';
            state.classList.add('mth-state-pending');
        }
        $('mthGraphCurrent').textContent = '—';
        $('mthGraphTrend').textContent = 'NO VERIFIED CURVE AVAILABLE';
        $('mthGraphStation').textContent = 'NO VERIFIED STATION DATA';
        $('mthGraphDistance').textContent = 'PREDICTION OFFLINE';
    }
    function hasUsableTideTimeline(payload) {
        if (!Array.isArray(payload?.timeline)) return false;
        const samples = payload.timeline.map(point => ({
            timestamp: Date.parse(point?.time),
            level: Number(point?.level)
        })).filter(point => Number.isFinite(point.timestamp) && Number.isFinite(point.level))
          .sort((a,b) => a.timestamp - b.timestamp);
        if (samples.length < 2) return false;
        return samples[samples.length - 1].timestamp - samples[0].timestamp >= 20 * 60 * 60 * 1000;
    }
    function drawTideGraph(payload, extremesPayload) {
        tideLog('GRAPH RENDER START', 'timelineSamples=' + (Array.isArray(payload?.timeline) ? payload.timeline.length : 'not-array') + '; extremes=' + (Array.isArray(extremesPayload?.extremes) ? extremesPayload.extremes.length : 0));
        const samples = Array.isArray(payload.timeline) ? payload.timeline.map(point => ({
            timestamp: Date.parse(point.time), level: Number(point.level)
        })).filter(point => Number.isFinite(point.timestamp) && Number.isFinite(point.level))
          .sort((a,b) => a.timestamp - b.timestamp) : [];
        if (samples.length < 2) throw new Error('The station did not return enough tide-height samples to draw a 24-hour graph.');
        tideLog('GRAPH SAMPLES VALID', 'count=' + samples.length + '; first=' + new Date(samples[0].timestamp).toISOString() + '; last=' + new Date(samples[samples.length-1].timestamp).toISOString());
        const startTime = samples[0].timestamp;
        const endTime = samples[samples.length - 1].timestamp;
        if (endTime - startTime < 20 * 60 * 60 * 1000) throw new Error('The tide provider returned less than 20 hours of prediction data.');
        const rawMin = Math.min(...samples.map(point => point.level));
        const rawMax = Math.max(...samples.map(point => point.level));
        const span = Math.max(0.1, rawMax - rawMin);
        const minLevel = rawMin - span * 0.12;
        const maxLevel = rawMax + span * 0.12;
        const x = timestamp => 54 + ((timestamp - startTime) / (endTime - startTime)) * 638;
        const y = level => 184 - ((level - minLevel) / (maxLevel - minLevel)) * 142;
        const path = samples.map((point,index) => (index ? 'L' : 'M') + x(point.timestamp).toFixed(2) + ' ' + y(point.level).toFixed(2)).join(' ');
        const area = path + ' L ' + x(endTime).toFixed(2) + ' 184 L ' + x(startTime).toFixed(2) + ' 184 Z';
        const grid = [0,1,2,3].map(i => {
            const level = maxLevel - (maxLevel - minLevel) * i / 3;
            const yy = 42 + i * 47.33;
            return '<line class="mth-graph-gridline" x1="54" y1="' + yy.toFixed(2) + '" x2="692" y2="' + yy.toFixed(2) + '"/>' +
                '<text class="mth-graph-axis-label" x="45" y="' + (yy + 3).toFixed(2) + '" text-anchor="end">' + level.toFixed(1) + '</text>';
        }).join('');
        const ticks = [0,6,12,18,24].map(hour => {
            const timestamp = startTime + (endTime - startTime) * hour / 24;
            const xx = x(timestamp);
            return '<line class="mth-graph-tick" x1="' + xx.toFixed(2) + '" y1="42" x2="' + xx.toFixed(2) + '" y2="190"/>' +
                '<text class="mth-graph-axis-label" x="' + xx.toFixed(2) + '" y="211" text-anchor="middle">' + tideLocalTime(timestamp,false) + '</text>';
        }).join('');
        const now = nowSnapshotTimestamp;
        const nowX = x(Math.max(startTime,Math.min(endTime,now)));
        const nearest = samples.reduce((best,point) => Math.abs(point.timestamp-now) < Math.abs(best.timestamp-now) ? point : best,samples[0]);
        const before = samples.filter(point => point.timestamp <= now).slice(-1)[0] || samples[0];
        const after = samples.find(point => point.timestamp > now) || samples[samples.length-1];
        const trend = after.level > before.level + 0.005 ? 'RISING' : (after.level < before.level - 0.005 ? 'FALLING' : 'NEAR SLACK');
        const extrema = Array.isArray(extremesPayload?.extremes) ? extremesPayload.extremes : [];
        const extremeMarks = extrema.map(event => {
            const timestamp = Date.parse(event.time);
            const level = Number(event.level);
            if (!Number.isFinite(timestamp) || !Number.isFinite(level) || timestamp < startTime || timestamp > endTime) return '';
            const isHigh = event.high === true || String(event.label || '').toLowerCase() === 'high';
            const label = isHigh ? 'H' : 'L';
            return '<circle class="mth-graph-extreme-dot" cx="' + x(timestamp).toFixed(2) + '" cy="' + y(level).toFixed(2) + '" r="4"/>' +
                '<text class="mth-graph-extreme-label" x="' + x(timestamp).toFixed(2) + '" y="' + (y(level) + (isHigh ? -10 : 17)).toFixed(2) + '" text-anchor="middle">' + label + '</text>';
        }).join('');
        const graph = $('mthTideGraph');
        tideLog('GRAPH SVG BUILD', 'pathLength=' + path.length + '; points=' + samples.length);
        graph.innerHTML = '<defs><linearGradient id="mthTideArea" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#72e5e0" stop-opacity=".28"/><stop offset="1" stop-color="#72e5e0" stop-opacity=".015"/></linearGradient></defs>' +
            grid + ticks + '<path class="mth-graph-area" d="' + area + '"/><path class="mth-graph-line" d="' + path + '"/>' +
            '<line class="mth-graph-now-line" x1="' + nowX.toFixed(2) + '" y1="32" x2="' + nowX.toFixed(2) + '" y2="190"/>' +
            '<text class="mth-graph-now-label" x="' + Math.max(65,Math.min(681,nowX)).toFixed(2) + '" y="25" text-anchor="middle">NOW</text>' +
            extremeMarks;
        graph.hidden = false;
        // Some mobile Safari/iOS stylesheet states keep this SVG at display:none
        // even after the hidden attribute is removed. Apply the visible layout
        // directly to the rendered graph so the valid prediction is never blank.
        graph.style.setProperty('display', 'block', 'important');
        graph.style.setProperty('width', '100%');
        graph.style.setProperty('height', 'auto');
        graph.style.setProperty('min-height', '195px');
        tideLog('GRAPH SVG INSERTED', 'hidden=' + graph.hidden + '; children=' + graph.childElementCount + '; viewBox=' + graph.getAttribute('viewBox'));
        const graphMessage = $('mthGraphMessage');
        if (graphMessage) {
            graphMessage.hidden = true;
            // The loading element has display:grid in its class rule, which can
            // override the browser's built-in [hidden] styling. Force it closed.
            graphMessage.style.setProperty('display', 'none', 'important');
        }
        $('mthGraphCurrent').textContent = nearest.level.toFixed(2) + ' M';
        tideLog('CURRENT HEIGHT SET', $('mthGraphCurrent').textContent);
        $('mthGraphTrend').textContent = trend + ' · ' + tideLocalTime(now,false) + ' LOCAL';
        $('mthGraphWindow').textContent = 'NEXT 24 HOURS';
        tideLog('FORECAST WINDOW SET', $('mthGraphWindow').textContent);
        $('mthGraphDatum').textContent = (payload.datum || 'STATION DATUM').toString().toUpperCase();
        const station = payload.station || {};
        $('mthGraphStation').textContent = (station.name || 'VERIFIED TIDE STATION').toString().toUpperCase();
        const distance = Number(payload.distance);
        $('mthGraphDistance').textContent = Number.isFinite(distance) ? distance.toFixed(1) + ' KM FROM LOCATION' : 'NEAREST PREDICTION STATION';
        // The graph-status badge is optional in the current markup. Its absence
        // must never prevent the valid curve, current height or event markers
        // from rendering.
        const state = $('mthGraphState');
        if (state) {
            state.textContent = 'LIVE PREDICTION';
            state.classList.remove('mth-state-pending');
        }
        const windowNode = $('mthGraphWindow');
        const graphWrap = $('mthTideGraphWrap');
        const graphStyle = window.getComputedStyle(graph);
        const windowStyle = window.getComputedStyle(windowNode);
        const graphRect = graph.getBoundingClientRect();
        const windowRect = windowNode.getBoundingClientRect();
        const wrapRect = graphWrap.getBoundingClientRect();
        let pathBounds = 'unavailable';
        try {
            const lineNode = graph.querySelector('.mth-graph-line');
            const bounds = lineNode && lineNode.getBBox();
            if (bounds) pathBounds = [bounds.x,bounds.y,bounds.width,bounds.height].map(value => Number(value.toFixed(1))).join(',');
        } catch (error) { pathBounds = 'getBBox failed: ' + error.message; }
        tideLog('RENDER GEOMETRY', 'graph=' + Math.round(graphRect.width) + 'x' + Math.round(graphRect.height) + '; wrap=' + Math.round(wrapRect.width) + 'x' + Math.round(wrapRect.height) + '; display=' + graphStyle.display + '; inlineDisplay=' + graph.style.getPropertyValue('display') + '; inlinePriority=' + graph.style.getPropertyPriority('display') + '; visibility=' + graphStyle.visibility + '; opacity=' + graphStyle.opacity + '; color=' + graphStyle.color + '; pathBounds=' + pathBounds);
        tideLog('WINDOW GEOMETRY', 'text=' + windowNode.textContent + '; rect=' + Math.round(windowRect.width) + 'x' + Math.round(windowRect.height) + '; display=' + windowStyle.display + '; visibility=' + windowStyle.visibility + '; opacity=' + windowStyle.opacity + '; color=' + windowStyle.color + '; fontSize=' + windowStyle.fontSize);
        tideLog('PARENT GEOMETRY', 'readout=' + Math.round($('mthGraphCurrent').parentElement.parentElement.getBoundingClientRect().width) + 'px; section=' + Math.round(root.querySelector('.mth-tide-graph-section').getBoundingClientRect().width) + 'px');
        tideLog('GRAPH RENDER COMPLETE', 'state=' + (state ? state.textContent : 'status element not present') + '; graphHidden=' + graph.hidden + '; window=' + $('mthGraphWindow').textContent);
    }
    async function loadTidePredictions() {
        const status = $('mthTideStatus');
        const message = $('mthTideMessage');
        if (!validLocation) {
            if (status) status.textContent = 'LOCATION COORDINATES UNAVAILABLE';
            if (message) message.textContent = 'Set valid coordinates for the selected GaugeIQ location to search for a nearby tide station.';
            setGraphUnavailable('Set valid coordinates for this GaugeIQ location to load a local tide profile.');
            return;
        }
        tideLog('TIDE LOAD START');
        const start = new Date(now.getTime());
        const end = new Date(start.getTime() + 24 * 60 * 60 * 1000);
        const extremesEnd = new Date(start.getTime() + 4 * 86400000);

        // Read both products from the single hourly snapshot embedded in the
        // dashboard response; opening the Tide card performs no network requests.
        const graphMessage = $('mthGraphMessage');
        if (graphMessage) graphMessage.textContent = 'Connecting to the tide prediction service…';
        const extremesRequest = readTideSnapshotPayload('extremes');
        const timelineRequest = readTideSnapshotPayload('timeline');

        let resolvedExtremesPayload = null;
        const applyTideAttribution = (...payloads) => {
            const node = $('mthTideAttribution');
            if (!node) return;
            const source = payloads
                .map(payload => payload?.station?.attribution)
                .find(value => typeof value === 'string' && value.trim() !== '');
            // Keep the complete attribution wording, but never display URLs or link targets.
            const plainAttribution = source ? source.trim()
                .replace(/\s*\(\s*https?:\/\/[^)]+\)/gi, '')
                .replace(/https?:\/\/\S+/gi, '')
                .replace(/\s{2,}/g, ' ')
                .replace(/\bModified:\s*see\s*$/i, 'Modified: source data modified')
                .trim() : '';
            node.textContent = plainAttribution;
            node.hidden = !plainAttribution;
        };

        const extremesUi = extremesRequest.then(extremesPayload => {
            resolvedExtremesPayload = extremesPayload;
            applyTideAttribution(extremesPayload, resolvedTimelinePayload);
            const station = extremesPayload.station || {};
            const distance = Number(extremesPayload.distance);
            if (!station.name || !Array.isArray(extremesPayload.extremes)) {
                if (status) status.textContent = 'INCOMPLETE STATION DATA';
                if (message) message.textContent = 'The tide provider returned an incomplete station prediction.';
                $('mthTideStation').textContent = 'INCOMPLETE STATION RESPONSE';
                $('mthTideDistance').textContent = 'VERIFICATION FAILED';
                return;
            }
            if (Number.isFinite(distance) && distance > 150) {
                if (status) status.textContent = 'NO SUITABLE COASTAL STATION';
                if (message) message.textContent = 'The nearest prediction station is ' + Math.round(distance) + ' km away. Distant predictions are not presented as local.';
                $('mthTideStation').textContent = 'STATION OUTSIDE LOCAL RANGE';
                $('mthTideDistance').textContent = Math.round(distance) + ' KM AWAY';
                return;
            }
            const events = extremesPayload.extremes.map(event => ({...event,timestamp:Date.parse(event.time)}))
                .filter(event => Number.isFinite(event.timestamp) && event.timestamp >= now.getTime() - 60000)
                .sort((a,b) => a.timestamp - b.timestamp);
            const nextHigh = events.find(event => event.high === true || String(event.label || '').toLowerCase() === 'high');
            const nextLow = events.find(event => event.low === true || String(event.label || '').toLowerCase() === 'low');
            if (!nextHigh && !nextLow) {
                if (status) status.textContent = 'NO UPCOMING TIDE EVENTS';
                if (message) message.textContent = 'The station did not return upcoming high or low water events.';
                $('mthTideStation').textContent = station.name.toUpperCase();
                $('mthTideDistance').textContent = Number.isFinite(distance) ? distance.toFixed(1) + ' KM FROM LOCATION' : 'NEAREST STATION';
                return;
            }
            const height = event => Number.isFinite(Number(event.level)) ? Number(event.level).toFixed(2) + ' m' : '—';
            $('mthNextHigh').textContent = nextHigh ? height(nextHigh) : '—';
            $('mthNextHighTime').textContent = nextHigh ? tideLocalTime(nextHigh.timestamp) : 'NOT AVAILABLE';
            $('mthNextLow').textContent = nextLow ? height(nextLow) : '—';
            $('mthNextLowTime').textContent = nextLow ? tideLocalTime(nextLow.timestamp) : 'NOT AVAILABLE';
            if (status) status.textContent = 'HARMONIC PREDICTIONS AVAILABLE';
            if (message) message.textContent = 'Upcoming high and low water from the nearest supported prediction station. Heights use that station’s chart datum.';
            $('mthTideStation').textContent = station.name.toUpperCase();
            $('mthTideDistance').textContent = Number.isFinite(distance) ? distance.toFixed(1) + ' KM FROM LOCATION' : 'NEAREST STATION';
            root.querySelector('.mth-tides .mth-state-pending')?.classList.remove('mth-state-pending');
            const tideState = root.querySelector('.mth-tides .mth-section-state');
            if (tideState && tideState.textContent.includes('DATA LINK')) tideState.textContent = 'STATION LINKED';
        }).catch(error => {
            tideLog('EXTREMES HANDLER FAILED', error?.stack || error?.message || String(error));
            if (status) status.textContent = 'TIDE DATA UNAVAILABLE';
            if (message) message.textContent = 'Nearby high/low tide events could not be loaded. ' + (error?.message || 'Please try again later.');
            $('mthTideStation').textContent = 'NO VERIFIED STATION DATA';
            $('mthTideDistance').textContent = 'PREDICTION OFFLINE';
        });

        // Render the 24-hour curve independently of the high/low event readout.
        let resolvedTimelinePayload = null;
        const timelineUi = timelineRequest.then(timelinePayload => {
            resolvedTimelinePayload = timelinePayload;
            applyTideAttribution(resolvedExtremesPayload, timelinePayload);
            tideLog('TIMELINE PAYLOAD RECEIVED', 'samples=' + (Array.isArray(timelinePayload?.timeline) ? timelinePayload.timeline.length : 'not-array') + '; station=' + (timelinePayload?.station?.name || 'none') + '; distance=' + timelinePayload?.distance);
            try { drawTideGraph(timelinePayload, null); } catch (error) { tideLog('GRAPH RENDER EXCEPTION', error?.stack || error?.message || String(error)); throw error; }
        }).catch(error => {
            tideLog('TIMELINE HANDLER FAILED', error?.stack || error?.message || String(error));
            setGraphUnavailable('The 24-hour tide timeline could not be loaded. ' + (error?.message || 'Please try again later.'));
        });

        // Add high/low markers if the second request succeeds, without making
        // its success a prerequisite for displaying the tide curve.
        extremesRequest.then(extremesPayload => {
            if (resolvedTimelinePayload) { tideLog('EXTREMES ARRIVED; ADDING MARKERS'); try { drawTideGraph(resolvedTimelinePayload, extremesPayload); } catch (error) { tideLog('MARKER RENDER EXCEPTION', error?.stack || error?.message || String(error)); } }
        }).catch(() => { /* High/low status is reported by extremesUi. */ });

        await Promise.all([extremesUi,timelineUi]);
    }
    loadTidePredictions().catch(error => {
        tideLog('TOP-LEVEL TIDE FAILURE', error?.stack || error?.message || String(error));
        const status = $('mthTideStatus');
        const message = $('mthTideMessage');
        if (status) if (status) status.textContent = 'TIDE DATA UNAVAILABLE';
        if (message) if (message) message.textContent = 'A verified nearby prediction could not be loaded. ' + (error && error.message ? error.message : 'Please try again later.');
        $('mthTideStation').textContent = 'NO VERIFIED STATION DATA';
        $('mthTideDistance').textContent = 'PREDICTION OFFLINE';
        setGraphUnavailable('A verified local tide curve could not be loaded. ' + (error && error.message ? error.message : 'Please try again later.'));
    });

    const nowSnapshotTimestamp = now.getTime();
    const nowText = new Intl.DateTimeFormat(undefined,{timeZone:zone,day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit',hour12:false});
    root.querySelector('.mth-live').setAttribute('aria-label','Server snapshot generated ' + nowText.format(now));
})();
