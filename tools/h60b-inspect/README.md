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
