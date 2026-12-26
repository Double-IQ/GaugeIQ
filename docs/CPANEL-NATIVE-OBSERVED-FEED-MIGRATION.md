# Independent satellite feed architecture

## Current target architecture

GaugeIQ's observed satellite feeds are independent. Each feed has its own acquisition, validation, publication, freshness status and last-good cache. A failure in one feed must never stop or blank another.

| Layer | Source and acquisition | Runtime processing |
|---|---|---|
| Cloud | EUMETSAT MTG-FCI Level 2 Cloud Mask, collection `EO:EUM:DAT:0678`, product `FCIL2CLM`; authenticated EUMDAC acquisition | NetCDF validation and native processing on the GaugeIQ host |
| Rain | Existing EUMETSAT satellite image-tile method, WMS layer `msg_fes:h60b` | Download and recolour source PNG tiles locally; no H60B NetCDF, FTP or home-server relay |
| Lightning | EUMETSAT MTG-LI Level 2 Lightning Flashes, collection `EO:EUM:DAT:0691`; authenticated EUMDAC acquisition | BODY NetCDF extraction, native decoder and local JSON publication |

GitHub is source control, CI, build and release distribution only. No scheduled GitHub workflow, GitHub data branch, raw GitHub URL or GitHub Actions job may acquire, decode, publish or serve live weather observations.

The cloud and lightning NetCDF workers must use the same direct authenticated EUMDAC acquisition approach. They remain independently scheduled and independently published. Rain remains on the earlier satellite image-tile implementation and must not be converted to NetCDF.

## Non-negotiable behaviour

- Keep cloud, rain and lightning acquisition/processing independent. A failure in one layer must not block or mark another layer unavailable.
- Publish each new feed payload only after download, decoding/rendering and validation succeed. Preserve the last known-good published data on any failure.
- Do not blank the map or discard the last usable animation during an outage. Prune old frames only after the replacement set has been completely prepared and atomically published.
- Preserve the existing map resolution, styling, opacity, layer order, animation behaviour and adaptive frame selection. Do not change unrelated radar, forecast, conditions, trends, alerts, schedules or cron jobs.
- Keep the existing satellite prefetch schedule unless a specific feed-specific worker cadence is required and approved. Do not add duplicate cron entries.
- Keep cloud and rain timestamps independent. Match rainfall observations to cloud frames using the existing adaptive timestamp-selection rules; do not fabricate timestamps or attach a rainfall image to an unrelated frame.
- Health panels must show separate cloud, rain and lightning freshness, last observation, last successful refresh and current worker state. Do not present a shared timestamp as though all feeds use one acquisition schedule.
- GitHub Actions may package the EUMDAC client and native decoders and run CI. It must not be a runtime data relay.
- No FTP, H60B NetCDF, H60B relay, home rain server, Cloudflare tunnel or inbound router port-forwarding is part of this architecture.

## Implementation status

### Lightning — local-only API cutover in progress

Completed in the current draft PR:
- `public/api/weather-map-lightning.php` serves only the local worker payload; the raw GitHub JSON fallback has been removed.
- Delayed source coverage changes the freshness status but does not discard the last locally published payload.
- The example config defaults to local-only.
- Regression tests assert there is no GitHub runtime fallback.
- The scheduled GitHub lightning data publisher workflow has been removed. The native worker's standalone EUMDAC client and decoder packaging workflows remain CI/build assets.

Still required:
- Verify authenticated EUMDAC acquisition and native decoder execution on the actual cPanel host.
- Verify the live API and map overlay against real local payloads.
- Update all lightning health/status surfaces to show the local worker's freshness and last result.

### Cloud — NetCDF migration not yet implemented

Target product contract (confirmed against the published MTG-FCI CLM product documentation and a 2026 study using this collection):
- Collection: `EO:EUM:DAT:0678`; Data Tailor product identifier: `FCIL2CLM`.
- NetCDF4 product variables include `cloud_state`, `quality_illumination`, `quality_MTG_parameters`, `quality_nwp_parameters` and `quality_overall_processing`.
- The full-disk grid is 5568×5568 at approximately 2 km sampling and a 10-minute repeat cycle.
- `cloud_state` is a NetCDF enum (base NC_BYTE): 0 not processed, 1 cloud-free, 2 cloud-contaminated, 3 cloud-filled/opaque, 4–5 dust, 6–7 ash, 8 snow/ice and 9 undefined. Only states 1–3 are cloud-mask candidates; dust/ash/snow/ice/undefined must not be painted as cloud.
- `quality_overall_processing` is also an enum: 0 not processed, 1 good quality/high confidence, 2 low confidence after restoral tests, 3 low confidence due to sunlight. The native decoder currently accepts only quality value 1.
- The 5568×5568 x/y axes are stored as NC_SHORT index values with `scale_factor`/`add_offset` scan-angle metadata. The grid mapping variable is `mtg_geos_projection` with geostationary height, ellipsoid and sweep-axis attributes; do not assume WKT or per-pixel latitude/longitude arrays.

A native C metadata inspector is in `tools/mtg-cloud/inspect_fci_clm.c`; a native geostationary tile decoder is in `tools/mtg-cloud/decode_fci_cloud.c`. The CI-only workflow `.github/workflows/mtg-fci-cloud-product-validation.yml` compiles them, checks synthetic NetCDF4 fixtures and conditionally downloads/inspects/decodes a real collection product when repository EUMDAC credentials are configured. These are build/test steps only; they are not a production worker or runtime dependency.

Before production decoder implementation:
1. Confirm authenticated EUMDAC search and download for the registered account.
2. Inspect one real downloaded NetCDF file to confirm exact variable/group paths, dimension order, coordinate units and direction, projection WKT/attributes, fill values and quality-flag encoding.
3. Verify the product footprint covers the configured GaugeIQ regions, including East London.
4. Implement the packaged native decoder to produce the existing 1024px cloud-mask source tiles from the native grid, then use the existing local cloud/RGB recolouring path.
5. Publish cloud product metadata and tiles atomically to a cloud-specific cache, preserving the previous published set on any failure.
6. Add synthetic fixture tests and real-product parity tests before wiring the cloud worker into the scheduled prefetch job.

The EUMETSAT Data Store guide documents EUMDAC CLI product customisation through the `download --tailor` option. A published study using this exact collection/product reports the required variables and cloud class meanings. The Destination Earth MTG-FCI reader documentation confirms the CLM 5568×5568, 2 km grid and projection-aware georeferencing.

Do not treat the existing MSG/SEVIRI WMS cloud mask (`msg_fes:clm`) as the new MTG-FCI NetCDF feed. It may remain only as the current display source until the new feed is validated and cut over.

### Rain — restore the historical satellite image-tile path

The target is the pre-native-NetCDF tile implementation from historical revision `4ea4672653ed2018d79a3614c9073103c13a1642`, not the H60B NetCDF architecture introduced later.


The first restoration components are now in the draft branch:
- `app/EumetsatRainfallTileRenderer.php` contains the historical WMS source-palette classifier and transparent recolouring, with regression tests.
- `app/ObservedRainfallMatcher.php` matches each cloud frame to a unique nearest rain observation within one hour.
- `public/api/weather-map-frames.php` reports rainfall WMS freshness independently and attaches optional rainfall observation timestamps without using them to select cloud frames.
- `public/api/weather-map-observation-tile.php` now accepts only the WMS rainfall source marker and 1024×1024 locally prepared tiles; old H60B NetCDF provenance is no longer accepted.
- The prefetch cron no longer returns early or passes a home rain-server timeline as its cloud selected-times schedule.

The WMS rainfall source-tile download, historical PNG recolouring, independent timestamp selection and prepared-marker publication are implemented in the draft branch. The public tile API only serves locally prepared WMS rainfall tiles with matching source provenance.

The native MTG-FCI cloud worker is now implemented in `cron/refresh-cloud-native-local.sh`. It authenticates directly to collection `EO:EUM:DAT:0678`, selects four hourly products where possible (30-minute fallback), reuses validated local products, validates new products with the native decoder, and atomically publishes a cloud catalogue. The prefetch cron starts cloud and lightning acquisition concurrently, using separate EUMDAC client state directories and independent worker locks/status files. The frames API uses native FCI product times, matches Natural Colour RGB within ten minutes and treats rainfall WMS imagery as an optional overlay matched within one hour. The native cloud decoder and PHP mask-to-PNG adapter are integrated into the prefetch tile pipeline.

Remaining work:
- Deploy the vendored cPanel glibc 2.28 native runtime to the target cPanel installation and run the runtime diagnostic there.
- Run all PHP, shell, native decoder, catalogue publisher, feed independence and newline-escaping tests on the final PR head.
- Verify the actual EUMETSAT WMS rainfall tile palette, dimensions and transparency against a real observation.
- Confirm rainfall WMS failures do not prevent cloud publication and that last-good rainfall/cloud frames survive failed refreshes.
- Verify the animation and overlays using Spectral-IQ before merge/deployment.
- Do not restore H60B NetCDF decoders, native-grid archives, H-SAF FTP, home-server ingestion or GitHub relay paths.

The historical code was recovered selectively. Do not roll back entire files or undo unrelated improvements.

## Existing lightning runtime components

The existing local MTG-LI worker provides the implementation pattern for the cloud worker:

- `cron/refresh-lightning-native-local.sh` authenticates with EUMETSAT credentials from private `config/observed-feeds.env`, searches collection `EO:EUM:DAT:0691`, downloads product archives, extracts BODY NetCDF chunks and invokes the packaged native decoder.
- `tools/mtg-lightning/extract_product_archives.php` performs safe archive extraction.
- `tools/mtg-lightning/publish_local.php` validates the payload and atomically publishes `latest.json`.
- `tools/mtg-lightning/native/linux-x86_64` contains the packaged native decoder and standalone EUMDAC client.
- `storage/observed-feed-state/lightning-refresh.json` records the worker's current state and last result.
- `public/api/weather-map-lightning.php` serves the local published payload only.

The cPanel worker uses the existing account and private file permissions; do not introduce a separate Linux service account without a demonstrated need. The cPanel host does not require Python, pip, a compiler or inbound network access for this worker.

## Status and admin requirements

The EUMETSAT health card must not imply that cloud and rain share a timestamp or one worker. It must show:
- Cloud NetCDF source, latest sensing time, age, last successful refresh and worker error.
- Rain satellite-image source, latest WMS observation time, age, last successful tile publication and worker error.
- Lightning NetCDF source, coverage end time, age, last successful publication and worker error.

The overall health summary may report the worst feed state, but each feed's state and last-good data must remain visible independently. An unavailable rain image must not change cloud or lightning status. A cloud worker failure must not suppress rain or lightning status.

## Tests and GitHub Actions audit

Update tests and workflows as each migration stage lands:
- Remove H60B NetCDF/home-server/FTP/relay tests when the corresponding runtime paths and all callers are removed.
- Replace them with tests for the restored WMS rain tile renderer, source palette classification, transparency, exact tile dimensions, independent timestamps and last-good preservation.
- Add tests for the MTG-FCI cloud NetCDF product contract, quality filtering, geolocation, region clipping, native decoder output and atomic publication.
- Keep MTG-LI archive safety, native decoder parity and local-only API tests.
- Add independent feed-health tests and ensure all admin indicators reflect the new source architecture.
- Keep CI/build workflows for the standalone EUMDAC client and native decoders. Remove scheduled acquisition/publisher workflows and GitHub data-branch references.
- Run the PHP/JavaScript syntax suites and all relevant feed-specific tests.
- Include the observed-feed logging check for accidental double-escaped newline sequences (`\\n` where a newline escape is intended), while preserving intentional literal backslashes and binary signatures.

## Private runtime configuration

The lightning worker currently reads these private values from `config/observed-feeds.env`:

```sh
EUMDAC_USER='...'
EUMDAC_PW='...'
# Optional only when config/local.php uses a custom weather_map_cache.directory:
# GAUGEIQ_WEATHER_MAP_CACHE='/absolute/path/to/weather-map-cache'
# Optional if the PHP 8.4 CLI is installed elsewhere:
# GAUGEIQ_PHP_BIN='/opt/cpanel/ea-php84/root/usr/bin/php'
```

Cloud acquisition uses the same EUMDAC credential names. Do not add H-SAF FTP credentials or rain-server tokens for the target architecture. Keep private credentials outside the public document root and out of Git.

Production root remains `/home/bicheveb/GaugeIQ`; public document root remains `/home/bicheveb/GaugeIQ/public`. The user works through cPanel UI and does not rely on an interactive Terminal workflow.

## Delivery and acceptance gates

Do not call the migration complete until all of the following are verified:
1. Cloud and lightning both acquire their own NetCDF products directly from EUMETSAT using authenticated EUMDAC.
2. Rain uses the restored satellite image-tile method and no H60B NetCDF/home-server/FTP/GitHub relay path remains in runtime.
3. Each feed publishes independently and preserves its last-good data on failure.
4. All map/status/admin surfaces show accurate independent source and freshness information.
5. Obsolete tests, cron wiring, configuration, docs and workflows have been removed or updated only after reference checks.
6. CI is green on the final PR head.
7. Spectral-IQ confirms the deployed cloud, rain and lightning map layers, animation and last-good behaviour.
8. The user approves merging and deployment.

The migration remains incomplete until the native cPanel package, final CI, real WMS rainfall verification and Spectral-IQ map verification are complete. The draft PR must remain unmerged until every gate above is satisfied.
