# H-SAF H60B sample inspection tools

These tools support both isolated H60B source diagnostics and GaugeIQ's cPanel-local native-grid publisher. Only the refresh worker publishes the live cache; the inspection and GeoTIFF utilities remain diagnostic.

## Source
H-SAF registered FTP: `ftphsaf.meteoam.it`
The downloader discovers the H60B directory from the authenticated FTP account.

## Scripts
- `fetch_h60b_sample.py` — discovers the H60B directory and downloads the newest `.nc.gz` sample; reused by the cPanel-local publisher.
- `refresh_h60b_local.py` — validates and atomically publishes timestamped `GIQH60B1` native grids into the existing local observation cache, retaining the newest 20 by default.
- `inspect_h60b_gzip.py` — checks gzip integrity, decompresses the NetCDF file, and reports file/header details.
- `decode_h60b.py` — decodes `rr`, applies the file-declared missing markers and scale/offset, summarizes `qind`, and geolocates requested points using the file's geostationary projection and `nx`/`ny` scan angles. Writes a CSV grid and JSON metadata.
- `export_h60b_geotiff.py` — exports rainfall and quality grids as north-up GeoTIFF files in the H60B geostationary CRS, then reopens them to verify dimensions and projection.
- `test_h60b_sample.py` — validates rainfall, quality index, scan-coordinate arrays, and geostationary projection metadata.

## Setup
Python 3.10+ recommended. Install dependencies:

```bash
python3 -m pip install numpy netCDF4 pyproj rasterio
```

Set credentials in your shell (never commit them):

```bash
export HSAF_FTP_USER='your registered username'
export HSAF_FTP_PASSWORD='your password'
```

## Run
From the GaugeIQ repository root:

```bash
mkdir -p storage/h60b-test
python3 tools/h60b-inspect/fetch_h60b_sample.py --out storage/h60b-test
python3 tools/h60b-inspect/inspect_h60b_gzip.py storage/h60b-test/<downloaded-file>.nc.gz
python3 tools/h60b-inspect/decode_h60b.py storage/h60b-test/<downloaded-file>.nc.gz --out storage/h60b-test/decoded --point-lat -32.9870 --point-lon 27.9325
python3 tools/h60b-inspect/test_h60b_sample.py storage/h60b-test/<downloaded-file>.nc.gz
```

Supply matching `--point-lat` and `--point-lon` arguments for additional point samples. The decoder accepts either `.nc.gz` or uncompressed `.nc`. The GeoTIFFs are diagnostic integration inputs, not yet connected to GaugeIQ's live rainfall pipeline. No GaugeIQ database or cache writes are performed.


## Automated source inspection

The GitHub Actions workflow `.github/workflows/h60b-inspect.yml` checks the upstream product independently of the styled WMS overlay. It downloads the newest sample, reads native `rr` rainfall and `qind` quality grids, geolocates GaugeIQ East London (`-32.9870, 27.9325`), compares WMS GetFeatureInfo responses with native wet pixels, and uploads the outputs as the `hsaf-h60b-inspection` artifact (7-day retention). **WMS GetFeatureInfo is not a numeric rainfall feed:** it returns rendered `RED_BAND`, `GREEN_BAND`, and `BLUE_BAND` style values, not native `rr` (mm/h) or `qind` (%).

Configure these repository Actions secrets under **Settings → Secrets and variables → Actions**:

- `HSAF_FTP_USER`
- `HSAF_FTP_PASSWORD`

The workflow fails early if either secret is missing; credentials are never printed or committed. It supports manual execution from **Actions → H-SAF H60B inspection → Run workflow**, and automatically runs when this diagnostics directory or the workflow changes on `main`.

A zero/missing rainfall value at East London is distinct from a missing feed. Use the surrounding rainfall raster and quality index to establish whether measurable rain exists nearby.


## Verified WMS/native comparison (17 December 2026)

The automated sample for 15:00 UTC reported:

- East London target pixel: `rr = 0.0 mm/h`, `qind = 31%`.
- Five nearest native wet pixels within 25 km: `0.2–0.4 mm/h`, approximately `19.82–23.97 km` away; all had `qind = 31%`.
- WMS GetFeatureInfo returned RGB style bands only. It returned `0,0,0` at all five native wet-pixel probe locations, so those responses cannot be interpreted as numeric rainfall or used to validate the native measurements.
- The target WMS response was `RGB = 223,242,190`; this is a rendered colour, not a rainfall rate.

**Implementation decision:** use the H-SAF native NetCDF `rr` and `qind` fields for numeric rain confirmation. Keep the WMS layer for visual display only. A target pixel reading of zero with low surrounding quality must not be reported as a confirmed dry area; nearby native rainfall and quality need to be considered separately.


## Production native-grid pipeline

### cPanel-native worker

- `tools/h60b-inspect/native/decode_h60b.c` is the native NetCDF/PROJ/zlib decoder. It reads `rr`, `qind`, `nx`, and `ny`, applies the source missing markers and rainfall scale/offset, geolocates valid wet pixels, and writes the existing `GIQH60B1` archive format.
- `.github/workflows/h60b-native-cpanel-build.yml` builds on AlmaLinux 8 (glibc 2.28 baseline), bundles the required non-glibc shared libraries and the PROJ coordinate database (`proj-data/proj.db`), and vendors the runtime under `tools/h60b-inspect/native/linux-x86_64`. The worker sets `PROJ_LIB` to the bundled database so coordinate transforms work without a system PROJ installation.
- `cron/refresh-h60b-native-local.sh` is the Python-free cPanel acquisition entrypoint. It uses host curl with a private temporary netrc file for authenticated passive FTP, downloads the newest source observation, invokes the bundled decoder, validates the exact timestamp, record count and gzip CRC through `validate_native_grid.php`, publishes the exact-time archive atomically, and retains the newest 20. It defaults to isolated staging; live publication requires `GAUGEIQ_OBSERVED_FEEDS_TARGET=live`.
- The native worker uses an independent `flock` lock and reads credentials from the ignored `config/observed-feeds.env`. Set `HSAF_FTP_REMOTE_DIR` only when the registered account uses a non-default product directory.
- `tools/observed-feeds/test-h60b-native-cron.sh` exercises the worker with mock FTP, a mock decoder and mock PHP validator. `tools/h60b-inspect/test_native_h60b_parity.py` compares the native output with the Python reference exporter using a generated NetCDF fixture; the native build workflow runs this parity test. `tests/h60b-native-validator.test.php` verifies timestamp, record-count, truncation and gzip-CRC rejection.
- The earlier `refresh_h60b_local.py` and Python export tools remain reference/diagnostic implementations and CI fixtures; the cPanel-native cron entrypoint does not require host Python.

### Existing GitHub fallback (retained until cPanel validation)

- `.github/workflows/h60b-inspect.yml` and the existing GitHub-backed publication path remain in place during migration.
- `cron/prefetch-eumetsat-observations.php` continues to use the existing fallback while `observed_feeds.h60b.local_only` is false. Do not disable the workflow or enable local-only mode until the native worker has passed real H-SAF acquisition, source parity, exact-time cache, freshness and API-consumption checks.

The native worker is not production-scheduled. The packaged runtime and authenticated source acquisition still require validation on the actual cPanel host. See `docs/CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md` for the staged migration sequence.

### Follow-up sample: 17 December 2026, 16:15 UTC

The retry-enabled workflow successfully fetched the next native sample:

- East London target pixel: **6.6 mm/h**, `qind = 30%`.
- Nearest native wet pixel: **1.84 km** away, also **6.6 mm/h** with `qind = 30%`.
- Five nearest wet pixels within 25 km measured **6.5–7.8 mm/h**, all with `qind = 30%`.
- WMS GetFeatureInfo returned rendered RGB `94,193,191` at the target and `0,0,0` at all five native wet-pixel probes.

This confirms the WMS RGB response cannot be converted into rainfall rates: at the same timestamp it does not reproduce the native rr/qind values, including directly over wet pixels.


### Native cPanel implementation

- `tools/h60b-inspect/native/decode_h60b.c` is the native NetCDF/PROJ/zlib decoder. It reads the source `rr`, `qind`, `nx`, and `ny` arrays, applies rainfall scale/offset and missing-value filters, geolocates valid wet pixels, and writes the same `GIQH60B1` archive format consumed by GaugeIQ.
- `.github/workflows/h60b-native-cpanel-build.yml` builds the decoder against the AlmaLinux 8 / glibc 2.28 baseline, bundles non-glibc shared libraries, and vendors the runtime into `tools/h60b-inspect/native/linux-x86_64` on this PR branch.
- `cron/refresh-h60b-native-local.sh` is the Python-free cPanel acquisition entrypoint. It uses the host's curl command for authenticated passive FTP, decodes the newest H60B NetCDF file with the bundled native executable, publishes the local cache, and retains 20 timestamped observations. It defaults to isolated staging; live publication is explicit.
- This is not production-ready until the native decoder passes source-fixture parity tests and the packaged runtime has been built and exercised on the target cPanel host. The native worker is not scheduled and no PHP local-only switch is enabled.
