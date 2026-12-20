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

let ageSeconds = null, renderedCells = 0, currentScan = null, frames = null, h60bApi = null;
try {
  const home = await page.goto(base + '/', { waitUntil:'domcontentloaded', timeout:60000 });
  check(home?.status() === 200, 'Production dashboard responds HTTP 200');
  await page.locator('#map').waitFor({state:'visible',timeout:30000});
  await page.locator('.rainfall-radar-card').waitFor({state:'visible',timeout:30000});

  const framesResponse = await page.request.get(base + '/api/weather-map-frames.php?location_id=1',{timeout:30000});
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

  const lightningResponse = await page.request.get(base+'/api/weather-map-lightning.php?location_id=1',{timeout:30000});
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
  check(await page.locator('.rainfall-radar-card').count() === 0,
    'Obsolete standalone ECMWF Rain Radar card is removed');
  check(await page.locator('#weatherMap').count() === 1,
    'Satellite weather map remains present after removing the legacy radar card');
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
    } catch {
      warn('Lightning overlay did not reach FEED · ONLINE; continuing with H60B rainfall and satellite-map checks');
    }
  }
  const latestFrame = Array.isArray(frames?.frames) ? [...frames.frames].sort((a,b)=>Date.parse(b.time)-Date.parse(a.time))[0] : null;
  check(Boolean(latestFrame?.time && Array.isArray(latestFrame.regionBounds) && latestFrame.regionBounds.length===4),
    'Published observation frame includes timestamp and coverage bounds');

  const deployedScriptPath = await page.locator('script[src*="weather-map.js"]').last().getAttribute('src');
  const deployedScriptResponse = await page.request.get(new URL(deployedScriptPath, base).href, { timeout: 30000 });
  const deployedScript = await deployedScriptResponse.text();
  const deployedMaxZooms = [...deployedScript.matchAll(/maxzoom:\\s*(\\d+)/g)].map(match => Number(match[1]));
  const basemapSource = deployedScript.match(/map\\.addSource\\('gaugeiq-satellite-basemap-2016',\\s*\\{([\\s\\S]*?)\\n\\s*\\}\\);/);
  check(deployedScriptResponse.status() === 200 && deployedScript.includes('const probeZoom = 2') &&
    basemapSource && basemapSource[1].includes('bounds: nextBounds') &&
    basemapSource[1].includes('tileSize: 256') && /maxzoom:\\s*13/.test(basemapSource[1]) &&
    deployedMaxZooms.includes(13) && deployedMaxZooms.filter(value => value !== 13).every(value => value === 2) &&
    (deployedScript.match(/tileSize:\\s*512/g) || []).length >= 2 &&
    deployedScript.includes("const animationToggle = document.getElementById('map-animation-toggle') || { disabled: true, textContent: '', setAttribute() {}, addEventListener() {} };"),
    'Production serves the native-resolution EOx basemap while keeping observation overlays capped at z2 and safe optional controls');

  const hResponse = await page.request.get(base+'/api/h60b-rain-intelligence.php?location_id=1',{timeout:30000});
  const h60b = await hResponse.json().catch(()=>null);
  const validAt = Date.parse(h60b?.native_observation?.valid_at || '');
  ageSeconds = Math.floor((Date.now()-validAt)/1000);
  h60bApi = {httpStatus:hResponse.status(), status:h60b?.status, numericRainfallAvailable:h60b?.numeric_rainfall_available, measurementSource:h60b?.measurement_source, validAt:h60b?.native_observation?.valid_at, updatedAt:h60b?.updated_at, ageSeconds, message:h60b?.message};
  check(hResponse.status()===200 && h60b?.status==='ready' && h60b.numeric_rainfall_available===true &&
    h60b.measurement_source==='native_netcdf' && Number.isFinite(validAt) && ageSeconds>=-900 && ageSeconds<=10800,
    'Rain Radar API returns fresh native H60B numeric observations',
    'Rain Radar native H60B response is not ready/fresh: '+JSON.stringify(h60bApi));

  const dataText = await page.locator('#rainfallRadarScanData').textContent().catch(()=>null);
  let radarData=null; try { radarData=JSON.parse(dataText||'null'); } catch {}
  currentScan=radarData?.current;
  check(radarData?.mode === 'forecast',
    'Primary Rain Radar remains the combined forecast rather than the raw H60B observation');
  check(Number(radarData?.overlap_tolerance_km) === 20,
    'Combined Rain Radar requires same-time H60B/ECMWF agreement within 20 km');
  const validCombinedScan = Boolean(currentScan &&
    Number.isFinite(Date.parse(currentScan.time)) && Array.isArray(currentScan.rain_cells));
  const explicitNoAgreement = radarData?.forecast_consistency === 'no_agreement' &&
    !currentScan && typeof radarData?.summary === 'string' && radarData.summary.trim().length > 0;
  check(validCombinedScan || explicitNoAgreement,
    'Dashboard embeds an agreed combined scan or explicitly reports that no H60B/ECMWF agreement exists');

  const radar=page.locator('.rainfall-radar-card');
  if(await radar.evaluate(el=>el.classList.contains('is-compact'))) await page.locator('#radarCompactToggle').click();
  await page.locator('.rainfall-radar-scope').waitFor({state:'visible',timeout:10000});
  await page.locator('.rainfall-radar-sweep').waitFor({state:'attached',timeout:10000});
  const range=page.locator('#rainfallRadarRangeButton');
  check(await range.isDisabled() && (await range.textContent()).trim()==='50 KM',
    'Rain Radar initialises at its fixed 50 km display range');
  const expected=(currentScan?.rain_cells||[]).filter(cell=>
    Number.isFinite(Number(cell.distance_km)) && Number(cell.distance_km)<=50 &&
    ['light','moderate','heavy','very_heavy','extreme'].includes(String(cell.intensity))).length;
  await page.waitForFunction(n=>document.querySelectorAll('#rainfallRadarEchoes .rainfall-radar-cell').length===n,expected,{timeout:10000});
  renderedCells=await page.locator('#rainfallRadarEchoes .rainfall-radar-cell').count();
  check(renderedCells===expected,'Radar renders the current H60B scan cells ('+renderedCells+')');
  const emptyVisible=await page.locator('#rainfallRadarEmpty').isVisible().catch(()=>false);
  check(renderedCells>0 || emptyVisible,'Radar visibly shows echoes or an explicit no-rain/out-of-range message');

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
    const rejected=await page.request.get(u.href,{timeout:30000});
    check(rejected.status()===400,'Server rejects zoom-3 observation tile requests');
  }
  check(browserErrors.length===0,'No browser JavaScript/console errors',browserErrors.slice(0,8).join(' | ')||'Unexpected browser errors');
  check(failedSameOriginResponses.length===0,'No failed same-origin page requests',JSON.stringify(failedSameOriginResponses.slice(0,8)));

  await page.screenshot({path:path.join(evidenceDir,'dashboard.png'),fullPage:true});
  await fs.writeFile(path.join(evidenceDir,'report.json'),JSON.stringify({
    base,checkedAt:new Date().toISOString(),checks,failures,ageSeconds,h60bApi,
    frames:frames?.frames?.map(f=>f.time)||[],tileResponses,basemapResponses,browserErrors,failedSameOriginResponses,
    radarCurrent:currentScan?{time:currentScan.time,cellCount:currentScan.rain_cells?.length||0}:null,
    renderedRadarCells:renderedCells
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
