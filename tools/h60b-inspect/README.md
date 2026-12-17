# H-SAF H60B sample inspection tools

These are isolated diagnostics; they do not modify GaugeIQ's live rainfall pipeline.

## Source
H-SAF registered FTP: `ftphsaf.meteoam.it`
The downloader discovers the H60B directory from the authenticated FTP account.

## Scripts
- `fetch_h60b_sample.py` — discovers the H60B directory and downloads the newest `.nc.gz` sample.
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

The inspection workflow now runs at :09 and :39 UTC and publishes the newest successfully decoded native observation to the `h60b-data` branch. The branch is intentionally force-updated and contains only the latest compressed grid and its metadata; it is not a historical archive.

- `export_h60b_native_grid.py` decodes native `rr` using the file's scale/offset, preserves the `qind` quality index, geolocates every measurable pixel using the NetCDF geostationary projection, and exports pixels at or above 0.2 mm/h.
- The compressed binary grid is published as `latest.h60b.gz`; the adjacent `latest.json` identifies its observation time, threshold, units and record format.
- GaugeIQ's scheduled EUMETSAT prefetch job downloads and caches this grid. `H60BNativeGrid` finds the nearest measurable native pixel for each configured location within 50 km.
- Rain Confirmation accepts H60B evidence only when `measurement_source=native_netcdf` and `numeric_rainfall_available=true`. It uses the native rainfall rate, pixel distance and qind quality index. Rendered WMS RGB responses are excluded from numeric confirmation.
- If the native file is delayed or unavailable, GaugeIQ retains the visual WMS diagnostics but marks native numeric rainfall unavailable; it does not silently treat rendered colours as measurements.

The latest-grid branch is public because the H-SAF product is freely redistributable under CC-BY-4.0. GaugeIQ must retain the H-SAF/EUMETSAT acknowledgement wherever native H60B data is presented.


### Follow-up sample: 17 December 2026, 16:15 UTC

The retry-enabled workflow successfully fetched the next native sample:

- East London target pixel: **6.6 mm/h**, `qind = 30%`.
- Nearest native wet pixel: **1.84 km** away, also **6.6 mm/h** with `qind = 30%`.
- Five nearest wet pixels within 25 km measured **6.5–7.8 mm/h**, all with `qind = 30%`.
- WMS GetFeatureInfo returned rendered RGB `94,193,191` at the target and `0,0,0` at all five native wet-pixel probes.

This confirms the WMS RGB response cannot be converted into rainfall rates: at the same timestamp it does not reproduce the native rr/qind values, including directly over wet pixels.
