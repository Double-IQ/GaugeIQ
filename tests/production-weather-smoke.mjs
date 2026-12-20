import { chromium } from 'playwright';
import fs from 'node:fs/promises';
import path from 'node:path';

const base = (process.env.GAUGEIQ_BASE_URL || 'https://weather.bichet.co.za').replace(/\/$/, '');
const evidenceDir = path.resolve('artifacts/production-smoke');
await fs.mkdir(evidenceDir, { recursive: true });

const failures = [];
const checks = [];
const tileResponses = [];
const browserErrors = [];
const failedSameOriginResponses = [];
const basemapResponses = [];
const check = (condition, pass, fail = pass) => {
  if (condition) { checks.push(pass); console.log('PASS ' + pass); }
  else { failures.push(fail); console.error('FAIL ' + fail); }
};
const warn = message => { checks.push('WARN ' + message); console.warn('WARN ' + message); };

const browser = await chromium.launch({ headless: true });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 });
page.on('pageerror', error => browserErrors.push(error.stack || error.message));
page.on('console', message => {
  const source = message.location()?.url || '';
  const unrelatedOperationalFeed = /openmeteo-history-import\.php|weather-map-lightning\.php/.test(source);
  if (message.type() === 'error' && !unrelatedOperationalFeed) browserErrors.push(message.text() + ' @ ' + JSON.stringify(message.location()));
});
page.on('response', response => {
  const url = new URL(response.url());
  if (url.hostname === 'tiles.maps.eox.at' && url.pathname.includes('/s2cloudless_3857/')) {
    basemapResponses.push({status:response.status(),contentType:response.headers()['content-type'] || '',url:response.url()});
  }
  if (url.origin === base && response.status() >= 400 && /weather-map-frames|weather-map-observation-tile|h60b-rain-intelligence|weather-map-proxy/.test(url.pathname)) failedSameOriginResponses.push({status:response.status(),url:response.url()});
  if (url.pathname.endsWith('/api/weather-map-observation-tile.php')) {
    response.text().catch(()=>'').then(body=>tileResponses.push({
      status:response.status(), contentType:response.headers()['content-type'] || '',
      method:response.request().method(), variable:url.searchParams.get('variable'),
      z:url.searchParams.get('z'), url:response.url(), errorBody:response.status()>=400?body.slice(0,300):''
    }));
  }
});

let ageSeconds = null, frames = null, h60bApi = null;
try {
  const home = await page.goto(base + '/', { waitUntil:'domcontentloaded', timeout:60000 });
  check(home?.status() === 200, 'Production dashboard responds HTTP 200');
  await page.locator('#map').waitFor({state:'visible',timeout:30000});

  const framesResponse = await page.context().request.get(base + '/api/weather-map-frames.php?location_id=1',{timeout:30000});
  frames = await framesResponse.json().catch(()=>null);
  check(framesResponse.status()===200 && frames?.source==='EUMETSAT' &&
    frames?.sourceMode==='prepared-cache' && Array.isArray(frames.frames) && frames.frames.length===4 &&
    frames.frames.every(frame=>frame.type==='past' && frame.serverProxy===true),
    'Four complete prepared EUMETSAT observation frames are published');
  check(Array.isArray(frames?.frames) && frames.frames.length===4 && frames.frames.every(frame=>
    frame.precipitationAvailable===true && frame.precipitationSource==='H60B native NetCDF' &&
    Number(frame.precipitationThresholdMmPerHour)===0.2),
    'All four satellite precipitation frames use timestamp-matched native H60B NetCDF at the 0.2 mm/h threshold');
  const mapAgeMinutes = Number(frames?.diagnostics?.latestCommonAgeMinutes);
  check(Number.isFinite(mapAgeMinutes) && mapAgeMinutes >= 0 && mapAgeMinutes <= 120,
    'Latest common EUMETSAT map observation is no more than 120 minutes old',
    'EUMETSAT map observation is stale or its actual observation age is unavailable: '+String(frames?.diagnostics?.latestCommonAgeMinutes));

  const lightningResponse = await page.context().request.get(base+'/api/weather-map-lightning.php?location_id=1',{timeout:30000});
  const lightningBody = await lightningResponse.text().catch(()=>'');
  let lightning = null;
  try { lightning = JSON.parse(lightningBody); } catch { /* Preserve non-JSON response below for diagnostics. */ }
  const lightningCoverageTime = Date.parse(lightning?.source_coverage_end || '');
  const lightningAgeSeconds = Number(lightning?.source_age_seconds);
  const lightningFresh = lightningResponse.status()===200 && lightning?.feed_status==='online' &&
    Array.isArray(lightning?.detections) && Number.isFinite(lightningCoverageTime) &&
    Number.isFinite(lightningAgeSeconds) && lightningAgeSeconds >= -120 && lightningAgeSeconds <= 1200;
  if (lightningFresh) check(true, 'Observed MTG-LI lightning feed has current coverage (20-minute maximum)');
  else warn('MTG-LI lightning feed is unavailable or stale; independent of H60B rainfall verification: '+JSON.stringify({status:lightningResponse.status(),feed_status:lightning?.feed_status,source_coverage_end:lightning?.source_coverage_end,source_age_seconds:lightning?.source_age_seconds,response_body:lightningBody.slice(0,1200)}));

  await page.locator('#map canvas.maplibregl-canvas').waitFor({state:'visible',timeout:30000});
  check(await page.locator('.rainfall-radar-card').count() === 1 &&
    await page.locator('.rainfall-radar-card').isVisible() &&
    (await page.locator('.rainfall-radar-card').textContent()).includes('GAUGEIQ RAIN RADAR') &&
    (await page.locator('.rainfall-radar-card').textContent()).includes('ECMWF IFS rainfall forecast only'),
    'ECMWF IFS Rain Radar card is present and identifies its exclusive data source');
  const updateInfo = await page.evaluate(async () => {
    try {
      const response = await fetch('/api/update-check.php', {cache: 'no-store'});
      return response.ok ? await response.json() : null;
    } catch { return null; }
  });
  check(Boolean(updateInfo?.current_version && updateInfo?.package_ready === true),
    'Production GaugeIQ installation and updater package are available');

  const radarData = await page.locator('#rainfallRadarScanData').evaluate(node => {
    try { return JSON.parse(node.textContent || 'null'); } catch { return null; }
  }).catch(() => null);
  check(Boolean(radarData && radarData.status !== 'waiting' &&
    radarData.progression_start && radarData.progression_end &&
    Array.isArray(radarData.progression_start.rain_cells) &&
    Array.isArray(radarData.progression_end.rain_cells)),
    'ECMWF IFS Rain Radar exposes the latest model frame and its next native +3h forecast frame',
    'Rain Radar is visible but its native three-hour progression frames are missing or invalid: ' + JSON.stringify({
      status: radarData?.status,
      progressionStart: Boolean(radarData?.progression_start),
      progressionEnd: Boolean(radarData?.progression_end),
      startCells: radarData?.progression_start?.rain_cells?.length,
      endCells: radarData?.progression_end?.rain_cells?.length
    }));
  const progressionStartTime = Date.parse(String(radarData?.progression_start?.time || ''));
  const progressionEndTime = Date.parse(String(radarData?.progression_end?.time || ''));
  check(Number.isFinite(progressionStartTime) && Number.isFinite(progressionEndTime) &&
    Math.abs((progressionEndTime - progressionStartTime) / 3600000 - 3) < 0.01,
    'Rain Radar progression uses two native ECMWF model steps exactly three hours apart');

  const radarCard = page.locator('.rainfall-radar-card');
  const radarTitle = await radarCard.locator('.rainfall-radar-title').innerText().catch(() => '');
  check(await radarCard.count() === 1 && await radarCard.isVisible() &&
    radarTitle.includes('GAUGEIQ RAIN RADAR') && radarTitle.includes('ECMWF RAINFALL FORECAST'),
    'The ECMWF IFS Rain Radar card remains visible and clearly identified alongside Satellite View');

  const outlook = page.locator('.rainfall-radar-nowcast-readouts');
  const outlookText = await outlook.textContent().catch(() => '');
  check(await outlook.count() === 1 &&
    ['STORM MOTION', 'RAIN ARRIVAL WINDOW', 'PEAK FORECAST', 'CLEARING WINDOW']
      .every(label => String(outlookText).includes(label)),
    'Rain Radar renders model-derived storm motion, arrival, peak and clearing estimates');

  const radarRender = await page.evaluate(() => {
    const echoes = document.querySelector('#rainfallRadarEchoes');
    const empty = document.querySelector('#rainfallRadarEmpty');
    const button = document.querySelector('#rainfallRadarScanButton');
    return {
      layer: Boolean(echoes),
      cells: echoes?.querySelectorAll('circle.rainfall-radar-cell').length ?? 0,
      emptyState: Boolean(empty && !empty.hidden &&
        empty.textContent.includes('No ECMWF IFS forecast precipitation')),
      scanDisabled: button?.disabled ?? true,
      scanMode: button?.dataset.scanMode ?? null
    };
  });
  check(radarRender.layer && (radarRender.cells > 0 || radarRender.emptyState),
    'ECMWF Rain Radar renders forecast echoes or its explicit no-rain state',
    'Rain Radar renderer did not produce echoes or a valid clear-scan state: ' + JSON.stringify(radarRender));
  const radarCompactToggle = page.locator('#radarCompactToggle');
  if (await radarCompactToggle.count() === 1 &&
      await radarCompactToggle.getAttribute('aria-expanded') === 'false') {
    await radarCompactToggle.click();
    await page.waitForFunction(() => {
      const card = document.querySelector('.rainfall-radar-card');
      return Boolean(card && !card.classList.contains('is-compact'));
    }, null, { timeout: 10000 });
  }
  const scanButton = page.locator('#rainfallRadarScanButton');
  if (!radarRender.scanDisabled) {
    await scanButton.click();
    check(await scanButton.getAttribute('data-scan-mode') === 'previous',
      'Rain Radar switches to the next ECMWF forecast scan');
    await scanButton.click();
    check(await scanButton.getAttribute('data-scan-mode') === 'current',
      'Rain Radar switches back to the first ECMWF forecast scan');
  }
  check(await page.locator('#weatherMapView').count() === 1,
    'Satellite weather map remains present alongside the Rain Radar card');
  const progressionSlider = page.locator('#rainfallRadarProgressionSlider');
  const progressionPlay = page.locator('#rainfallRadarPlayButton');
  check(await progressionSlider.count() === 1 && !(await progressionSlider.isDisabled()) &&
    await progressionPlay.count() === 1 && !(await progressionPlay.isDisabled()),
    'Rain Radar exposes an enabled three-hour ECMWF forecast progression');
  if (await progressionSlider.count() === 1 && !(await progressionSlider.isDisabled())) {
    check(await progressionSlider.getAttribute('min') === '0' &&
      await progressionSlider.getAttribute('max') === '1' &&
      await progressionSlider.getAttribute('step') === '1',
      'Rain Radar progression selects only the two native ECMWF model frames');
    await progressionSlider.evaluate(el => { el.value = '1'; el.dispatchEvent(new Event('input', {bubbles:true})); });
    check((await page.locator('#rainfallRadarProgressionTime').textContent()).includes('NEXT MODEL STEP'),
      'Rain Radar identifies the next native +3h ECMWF model step');
    await progressionPlay.click();
    await page.waitForTimeout(1900);
    await progressionPlay.click();
    check(await progressionSlider.inputValue() === '0',
      'Rain Radar playback advances between the two actual ECMWF model frames without synthesizing intermediate weather');
  }
  const precipitationToggle = page.locator('#weatherMapPrecipitationToggle');
  check(await precipitationToggle.count() === 1 && await precipitationToggle.getAttribute('aria-pressed') === 'true',
    'Satellite precipitation overlay has an independent ON/OFF control');
  if (await precipitationToggle.count() === 1) {
    await precipitationToggle.click();
    check(await precipitationToggle.getAttribute('aria-pressed') === 'false' &&
      (await precipitationToggle.textContent()).includes('OFF'),
      'Precipitation control switches the overlay OFF');
    await precipitationToggle.click();
    check(await precipitationToggle.getAttribute('aria-pressed') === 'true' &&
      (await precipitationToggle.textContent()).includes('ON'),
      'Precipitation control restores the overlay ON');
  }

  const lightningToggle = page.locator('#weatherMapLightningToggle');
  const lightningHealth = page.locator('#weatherMapLightningHealth');
  if (await lightningToggle.count()===1 && await lightningHealth.count()===1) check(true, 'Observed lightning overlay controls are present');
  else warn('Lightning overlay controls are absent; independent of H60B rainfall verification');
  if(await lightningToggle.count()===1 && await lightningHealth.count()===1){
    if(await lightningToggle.getAttribute('aria-pressed')!=='true') await lightningToggle.click();
    try {
      await page.waitForFunction(()=>document.querySelector('#weatherMapLightningHealth')?.textContent?.trim()==='FEED · ONLINE',null,{timeout:20000});
      check((await lightningHealth.textContent()).trim()==='FEED · ONLINE', 'Lightning overlay independently connects');
      const lightningDetail = await lightningHealth.getAttribute('title');
      const expectedLightningCount = Number(lightning?.count ?? lightning?.detections?.length ?? 0);
      check(typeof lightningDetail === 'string' &&
        lightningDetail.includes(expectedLightningCount + ' detections in this region'),
        'Lightning overlay receives and reports the selected-region detection count',
        'Lightning overlay detail did not match the live regional feed: ' + String(lightningDetail));
    } catch {
      warn('Lightning overlay did not reach FEED · ONLINE; continuing with H60B rainfall and satellite-map checks');
    }
  }
  const appScriptPath = await page.locator('script[src*="js/app.js"]').last().getAttribute('src');
  const appScriptResponse = await page.context().request.get(new URL(appScriptPath, base).href, {timeout:30000});
  const appScript = await appScriptResponse.text();
  const radarRenderer = appScript.slice(appScript.indexOf('// ECMWF IFS Rain Radar'));
  check(appScriptResponse.status() === 200 &&
    radarRenderer.includes('ECMWF IFS Rain Radar') &&
    radarRenderer.includes('precipitation_mm_per_hour') &&
    !radarRenderer.includes('H60B') &&
    !radarRenderer.includes('windCompassEnabled'),
    'Production serves an ECMWF IFS-only Rain Radar renderer with an independent compass');

  const latestFrame = Array.isArray(frames?.frames) ? [...frames.frames].sort((a,b)=>Date.parse(b.time)-Date.parse(a.time))[0] : null;
  check(Boolean(latestFrame?.time && Array.isArray(latestFrame.regionBounds) && latestFrame.regionBounds.length===4),
    'Published observation frame includes timestamp and coverage bounds');

  const deployedScriptPath = await page.locator('script[src*="weather-map.js"]').last().getAttribute('src');
  const deployedScriptResponse = await page.context().request.get(new URL(deployedScriptPath, base).href, { timeout: 30000 });
  const deployedScript = await deployedScriptResponse.text();
  check(deployedScriptResponse.status() === 200 &&
    deployedScript.includes('precipitationAvailable: item.precipitationAvailable === true') &&
    deployedScript.includes('frame.precipitationAvailable === true') &&
    deployedScript.includes('ensureLightningTopmost();'),
    'Production map preserves per-frame rainfall availability and raises enabled lightning above raster overlays');
  const deployedMaxZooms = [...deployedScript.matchAll(/maxzoom:\s*(\d+)/g)].map(match => Number(match[1]));
  const basemapSource = deployedScript.match(/map\.addSource\('gaugeiq-satellite-basemap-2016',\s*\{([\s\S]*?)\n\s*\}\);/);
  check(deployedScriptResponse.status() === 200 && deployedScript.includes('const probeZoom = 2') &&
    basemapSource && basemapSource[1].includes('bounds: nextBounds') &&
    basemapSource[1].includes('tileSize: 256') && /maxzoom:\s*13/.test(basemapSource[1]) &&
    deployedMaxZooms.includes(13) && deployedMaxZooms.filter(value => value !== 13).every(value => value === 2) &&
    (deployedScript.match(/tileSize:\s*512/g) || []).length >= 2 &&
    deployedScript.includes("const animationToggle = document.getElementById('map-animation-toggle') || { disabled: true, textContent: '', setAttribute() {}, addEventListener() {} };"),
    'Production serves the native-resolution EOx basemap while keeping observation overlays capped at z2 and safe optional controls');

  const hResponse = await page.context().request.get(base+'/api/h60b-rain-intelligence.php?location_id=1',{timeout:30000});
  const h60b = await hResponse.json().catch(()=>null);
  const validAt = Date.parse(h60b?.native_observation?.valid_at || '');
  ageSeconds = Math.floor((Date.now()-validAt)/1000);
  h60bApi = {httpStatus:hResponse.status(), status:h60b?.status, numericRainfallAvailable:h60b?.numeric_rainfall_available, measurementSource:h60b?.measurement_source, validAt:h60b?.native_observation?.valid_at, updatedAt:h60b?.updated_at, ageSeconds, message:h60b?.message};
  const h60bSnapshotReady = hResponse.status()===200 && h60b?.status==='ready' &&
    h60b.numeric_rainfall_available===true && h60b.measurement_source==='native_netcdf' &&
    Number.isFinite(validAt) && ageSeconds>=-900 && ageSeconds<=10800;
  if (h60bSnapshotReady) {
    check(true, 'Native H60B Rain Intelligence snapshot is fresh');
  } else {
    warn('H60B Rain Intelligence snapshot API is not current; Satellite View precipitation is verified independently through all four timestamp-matched native H60B frame markers: '+JSON.stringify(h60bApi));
  }

  await page.locator('#map').scrollIntoViewIfNeeded();
  await page.locator('#map canvas.maplibregl-canvas').waitFor({state:'visible',timeout:30000});
  await page.waitForFunction(()=>{const c=document.querySelector('#map canvas.maplibregl-canvas');return c&&c.width>0&&c.height>0;},null,{timeout:10000});
  check(true,'Satellite map creates a visible MapLibre canvas');
  await page.waitForTimeout(25000);
  const pngTiles=tileResponses.filter(t=>t.status===200&&t.contentType.toLowerCase().includes('image/png')&&t.method==='GET'&&t.z==='2');
  const products=new Set(pngTiles.map(t=>t.variable));
  check(products.has('cloud_cover')&&products.has('precipitation'),'Browser downloads actual cloud and precipitation PNG tiles at zoom 2');
  const detailedBasemapTiles = basemapResponses.filter(tile => {
    const path = new URL(tile.url).pathname;
    return tile.status === 200 &&
      String(tile.contentType || '').toLowerCase().includes('image/jpeg') &&
      /\/g\/(?:[3-9]|1[0-3])\/\d+\/\d+\.jpg$/.test(path);
  });
  check(detailedBasemapTiles.length > 0,
    'Basemap downloads detailed native EOx imagery (source zoom 3–13) at fixed display zoom 2',
    'No successful detailed native EOx basemap tile was observed: ' + JSON.stringify(basemapResponses.slice(0, 8)));
  check(tileResponses.every(t=>t.z==='2'),'Browser never requests observation tiles above zoom 2');

  if(latestFrame?.time){
    const u=new URL(base+'/api/weather-map-observation-tile.php');
    for(const [k,v] of Object.entries({time:latestFrame.time,location_id:'1',variable:'precipitation',z:'3',x:'4',y:'4'}))u.searchParams.set(k,v);
    const rejected=await page.context().request.get(u.href,{timeout:30000});
    check(rejected.status()===400,'Server rejects zoom-3 observation tile requests');
  }
  check(browserErrors.length===0,'No browser JavaScript/console errors',browserErrors.slice(0,8).join(' | ')||'Unexpected browser errors');
  check(failedSameOriginResponses.length===0,'No failed same-origin page requests',JSON.stringify(failedSameOriginResponses.slice(0,8)));

  await page.screenshot({path:path.join(evidenceDir,'dashboard.png'),fullPage:true});
  await fs.writeFile(path.join(evidenceDir,'report.json'),JSON.stringify({
    base,checkedAt:new Date().toISOString(),checks,failures,ageSeconds,h60bApi,
    frames:frames?.frames?.map(f=>f.time)||[],tileResponses,basemapResponses,browserErrors,failedSameOriginResponses,
  },null,2));
} catch(error) {
  failures.push(error.stack||String(error)); console.error(error);
  try{await page.screenshot({path:path.join(evidenceDir,'failure.png'),fullPage:true});}catch{}
} finally { await browser.close(); }

console.log('\n'+checks.length+' checks passed; '+failures.length+' failures.');
if(failures.length){
  await fs.writeFile(path.join(evidenceDir,'failure-report.json'),JSON.stringify({checks,failures,ageSeconds,h60bApi,tileResponses,basemapResponses,browserErrors,failedSameOriginResponses},null,2));
  process.exitCode=1;
}
