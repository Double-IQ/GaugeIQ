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


## Runtime boundary

The cPanel-native worker is the sole production H60B decoding and cache-publication path. GitHub Actions retrieves and publishes only the original H60B NetCDF source files; cPanel fetches those files over HTTPS and performs all decoding and processing locally.

## Production native-grid pipeline

### cPanel-native worker

- `tools/h60b-inspect/native/decode_h60b.c` is the native NetCDF/PROJ/zlib decoder. It reads `rr`, `qind`, `nx`, and `ny`, applies the source missing markers and rainfall scale/offset, geolocates valid wet pixels, and writes the existing `GIQH60B1` archive format.
- `.github/workflows/h60b-native-cpanel-build.yml` builds on AlmaLinux 8 (glibc 2.28 baseline), bundles the required non-glibc shared libraries and the PROJ coordinate database (`proj-data/proj.db`), and vendors the runtime under `tools/h60b-inspect/native/linux-x86_64`. The worker sets `PROJ_LIB` to the bundled database so coordinate transforms work without a system PROJ installation.
- `cron/refresh-h60b-native-local.sh` is the Python-free cPanel acquisition entrypoint. It uses host curl with a private temporary netrc file for authenticated passive FTP, downloads the newest source observation, invokes the bundled decoder, validates the exact timestamp, record count and gzip CRC through `validate_native_grid.php`, publishes the exact-time archive atomically, and retains the newest 20. It defaults to isolated staging; live publication requires `GAUGEIQ_OBSERVED_FEEDS_TARGET=live`.
- The native worker uses an independent `flock` lock and reads credentials from the ignored `config/observed-feeds.env`. Set `HSAF_FTP_REMOTE_DIR` only when the registered account uses a non-default product directory.
- `tools/observed-feeds/test-h60b-native-cron.sh` exercises the worker with mock FTP, a mock decoder and mock PHP validator. `tools/h60b-inspect/test_native_h60b_parity.py` compares the native output with the Python reference exporter using a generated NetCDF fixture; the native build workflow runs this parity test. `tests/h60b-native-validator.test.php` verifies timestamp, record-count, truncation and gzip-CRC rejection.
- The earlier `refresh_h60b_local.py` and Python export tools remain reference/diagnostic implementations and CI fixtures; the cPanel-native cron entrypoint does not require host Python.

### cPanel-native decoding with GitHub source-file relay

- `.github/workflows/h60b-source-relay.yml` retrieves the rolling original NetCDF files and publishes them to the `h60b-source` branch.
- `cron/refresh-h60b-native-local.sh` is invoked by the existing satellite prefetch cron, fetches exact source frames over HTTPS, and writes decoded grids to the local cache consumed by the map.
- Missing exact-time source frames remain unavailable; GitHub transports source files only and never supplies decoded map grids.

The native worker is invoked by the existing satellite prefetch cron. The packaged decoder is parity-tested in CI; successful live acquisition still depends on the cPanel host reaching the registered H-SAF FTP service. See `docs/CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md` for operational details.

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
- The native decoder is built and parity-tested in CI. Production acquisition still depends on the cPanel host successfully reaching the registered H-SAF FTP service; the worker writes directly to the live cache and the map never falls back to GitHub.


## Current H60B delivery architecture

The scheduled workflow `.github/workflows/h60b-source-relay.yml` retrieves the original H-SAF H60B `.nc.gz` files and publishes a rolling 20-frame source archive on the `h60b-source` branch. It does not decode or transform the NetCDF data. The cPanel worker `cron/refresh-h60b-native-local.sh` fetches the manifest and exact matching source files over HTTPS, then runs the packaged native decoder locally and writes the existing GaugeIQ native-grid cache. The cPanel host no longer needs outbound FTP access to H-SAF, and H-SAF credentials are held only as GitHub Actions secrets.

GitHub is a source-file transport relay only. It is not involved in GaugeIQ's NetCDF decoding, precipitation processing, cache generation, tile serving, or map rendering. The relay keeps only the latest 20 original source files; cPanel keeps its own bounded local native-grid cache.
