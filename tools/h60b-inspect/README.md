# GaugeIQ H60B numerical inspector

This is an isolated diagnostic utility. It is **not called by GaugeIQ's production cron** and does not alter the live EUMETSAT PNG pipeline.

## Purpose

- Open a downloaded H SAF H60B NetCDF-4 file (plain `.nc` or outer gzip `.nc.gz`).
- Read the native `rr` and `qind` numeric datasets from the HDF5 container.
- Report dimensions, source attributes, missing-value handling, raw value ranges, and scaled ranges.
- Inventory group/root and projection metadata, plus small one-dimensional coordinate arrays, without loading large ancillary rasters.
- Fail closed if the expected 3712 × 3712 y,x arrays are absent or disagree.

H SAF's post-1 July 2025 encoding uses a rainfall scale factor of 0.1 and missing value -99. The inspector uses file attributes when available and applies the documented -99 fallback. It inventories native coordinate axes and projection attributes, includes ellipsoidal geostationary forward/inverse math for the H SAF sweep-y grid, with an East London control point independently cross-checked against PROJ, provides native-integer bilinear interpolation gated by the `qind` quality field, and renders 256×256 Web Mercator XYZ PNG tiles directly from native numerical samples. It is still isolated: there is no production cron integration or frame publication. The projection equations are independently implemented from the published PROJ geostationary method.

## Build

Requires Go 1.25 or newer:

```sh
go mod tidy
go test ./...
go build -o h60b-inspect .
```

## Run

```sh
./h60b-inspect h60_YYYYMMDD_HHMM_fdk.nc.gz
```

Use `./h60b-inspect info file.nc` to print the HDF5 library's raw dataset shape metadata when diagnosing an unfamiliar file. The JSON report is written to standard output. The utility expands gzip to a temporary file with a 512 MiB safety limit and removes that temporary file on exit.

Render one numerical XYZ tile directly from the NetCDF sample:

```sh
./h60b-inspect render h60_YYYYMMDD_HHMM_fdk.nc.gz 2 2 1 /tmp/h60b-z2-x2-y1.png
```

The renderer reads the CF grid-mapping and x/y coordinate variables from the file, applies the source packing/missing-value metadata, uses `qind` as a quality gate, and colours only after native numerical interpolation. For a whole region and zoom range in one pass (one file load):

```sh
./h60b-inspect render-bounds h60_YYYYMMDD_HHMM_fdk.nc.gz 11.8682 -41.9701 43.9968 -24.0038 2 4 /tmp/h60b-tiles 2026-12-05T00:00:00Z
```

This writes a standard `z/x/y.png` tree plus an atomic `frame-manifest.json` only after every tile has completed. When an expected RFC3339 timestamp is supplied, rendering refuses to proceed unless it exactly matches the H60B filename timestamp. The manifest records the exact UTC timestamp parsed from the H60B filename, source packing/nodata values, region window, and complete tile list for downstream cloud-frame synchronization. The batch path projects the region boundary first and reads only the required H60B source-grid window (with bilinear padding), rather than decompressing the entire 3712×3712 rainfall and quality arrays. The tool is still isolated: production frame synchronization, cache publication, cron integration, and server runtime compatibility are not wired in.

## Validation boundary

A successful report verifies HDF5 structure and numeric decoding only. Before this data can replace the live rainfall imagery, GaugeIQ still needs independent geolocation/orientation validation against the H SAF grid definition and a same-timestamp visual comparison. The production map must continue using its existing pipeline until those checks pass.


Synthetic integration check: a generated HDF5 fixture matching the 3712×3712 layout (int16 `rr`, int8 `qind`) exercised the real decoder and region renderer. The saved southern-Africa bounds produced seven z2–z4 tiles in about 0.3 seconds on the test container. This validates the processing path and performance only; it is not validation of the actual H SAF sample.


### cPanel/PHP execution preflight

`h60b-preflight.php` is a CLI-only, non-publishing check for shared hosting. It verifies that PHP can launch the static binary with `proc_open`, runs the exact-timestamp render, then verifies the manifest and every listed PNG exists. It does not touch GaugeIQ's production cache.

```sh
php h60b-preflight.php /path/to/h60_YYYYMMDD_HHMM_fdk.nc.gz 2026-12-05T00:00:00Z 11.8682 -41.9701 43.9968 -24.0038 2 4 /path/to/staging
```

The binary defaults to `h60b-inspect-linux-amd64` beside the PHP script; an optional final argument overrides it. The host must allow `proc_open` and execute Linux x86-64 binaries.


### End-to-end H-SAF FTP preflight

For a server-side test without re-uploading the NetCDF file, copy `config/h60b-credentials.example.php` to `config/h60b-credentials.php` and enter the registered H-SAF FTP username/password. The real credentials file is ignored by Git and lives outside the public web root.

Upload the static Linux x86-64 Actions artifact as `h60b-inspect-linux-amd64` beside these scripts, with executable permissions. Then run from cPanel's cron command interface:

```sh
/opt/cpanel/ea-php84/root/usr/bin/php -q /home/bicheveb/GaugeIQ/tools/h60b-inspect/h60b-ftp-preflight.php 20261205_0000
```

The script downloads the exact H60B file from the official FTP path, checks the gzip file, runs the numerical renderer with exact timestamp matching, and verifies every PNG listed in the tile-set manifest. It keeps the downloaded sample and diagnostic tiles under the private, Git-ignored `storage/h60b-test/` directory so they can be inspected in cPanel File Manager; it never touches the live weather-map cache. It requires PHP cURL, `proc_open`, and permission to execute a Linux x86-64 binary.
