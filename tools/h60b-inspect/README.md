# H-SAF H60B sample inspection tools

These are isolated diagnostics; they do not modify GaugeIQ's live rainfall pipeline.

## Source
H-SAF registered FTP: `ftphsaf.meteoam.it`
Product directory: `/products/h60B/h60_cur_mon_data/`

## Scripts
- `fetch_h60b_sample.py` — lists the product directory and downloads the newest `.nc.gz` sample.
- `inspect_h60b_gzip.py` — checks the gzip stream, decompresses the NetCDF file, and reports file/header details.
- `decode_h60b.py` — standalone decoder for the NetCDF `rr` rainfall-rate variable. Applies packed scale/offset and missing-value rules explicitly; writes a CSV grid and JSON metadata.
- `test_h60b_sample.py` — validates variable names, units, scale factor, missing values, dimensions, timestamp/coverage metadata and decoded value range.

## Setup
Python 3.10+ recommended. Install optional dependencies for NetCDF decoding:

```bash
python3 -m pip install numpy netCDF4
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
python3 tools/h60b-inspect/decode_h60b.py storage/h60b-test/<downloaded-file>.nc.gz --out storage/h60b-test/decoded
python3 tools/h60b-inspect/test_h60b_sample.py storage/h60b-test/<downloaded-file>.nc.gz
```

The fetch script prints the selected filename; use that exact filename in the next commands. The decoder accepts either `.nc.gz` or an uncompressed `.nc`. Output is diagnostic only—no GaugeIQ database or cache writes.
