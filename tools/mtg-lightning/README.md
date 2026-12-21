# MTG-LI Lightning decoder

This folder contains the deterministic NetCDF decoder for GaugeIQ's observed-lightning layer.

## Product contract

- EUMETSAT collection: `EO:EUM:DAT:0691` (MTG-LI Level 2 Lightning Flashes).
- Product archives contain NetCDF-4 BODY detection chunks, quicklooks and a TRAIL statistics file.
- BODY files expose `flash_time`, `latitude`, `longitude` and optional flash fields at the NetCDF root. The `flashes` value is a root dimension, not a NetCDF group.
- TRAIL files contain summary statistics and are never decoded as individual detections.
- Required variables: `flash_time`, `latitude`, `longitude`.
- Optional fields: `flash_id`, `radiance`, `number_of_events`, `number_of_groups`, `flash_duration`.
- `flash_time` is UTC seconds since 2000-01-01.
- Coordinates use the NetCDF scale/offset metadata; netCDF4 auto-scaling is deliberately enabled.
- Output is compact JSON restricted to the latest 30 minutes, including the actual product coverage start/end timestamps.
- The decoder filters BODY entries by filename when BODY and TRAIL files are both present.

EUMETSAT's L2 flash coordinates are geodetic positions represented by weighted averages of contributing event positions. GaugeIQ treats them as observed detection positions and does not substitute forecast/model lightning.

## Local validation

```sh
python -m pip install netCDF4 numpy pytest
python -m pytest -q tools/mtg-lightning/test_decode_lightning.py
python tools/mtg-lightning/decode_lightning.py --input-dir ./sample --output ./latest.json
```

## Native decoder evaluation (isolated)

`decode_lightning.c` is an experimental NetCDF-C implementation intended for the GaugeIQ cPanel host, where PHP subprocess functions and compiler/development packages are unavailable. It is built and tested separately from the production publisher.

- It accepts the same already-downloaded NetCDF input directory and CLI arguments as the Python reference decoder.
- It preserves the compact JSON schema, 30-minute window, South African publish bounds, BODY/root-dimension handling, scale/offset decoding, fill masking, flash IDs and BLAKE2s source IDs.
- The isolated `.github/workflows/mtg-li-native-validation.yml` workflow compiles with strict warnings and compares native output byte-for-field with the Python reference decoder using generated NetCDF fixtures.
- This native implementation does **not** change EUMDAC acquisition, the scheduled publisher, the `lightning-data` branch or the live PHP endpoint. Do not deploy it until parity tests pass and a glibc 2.28-compatible runtime bundle has been built and tested on the cPanel host.

## Acquisition and publishing

- EUMDAC 4.0 authentication uses the GitHub Actions secrets `EUMDAC_USER` and `EUMDAC_PW`; credentials never enter the repository or browser.
- `.github/workflows/mtg-lightning-connection-check.yml` validates a single real product and preserves a short-lived sample artifact.
- `.github/workflows/mtg-lightning-publish.yml` searches recent products, downloads the recent product set, decodes the BODY chunks and publishes `data/latest.json` to the dedicated `lightning-data` branch.
- The publisher runs every 10 minutes after it is merged to the default branch. A feature-branch push is used to validate acquisition and publishing without touching the live dashboard.
- The PHP map API reads the public data branch, caches it server-side and returns detections filtered to the currently selected GaugeIQ region plus a 50 km edge buffer.
- The browser requests only that region-filtered API response. The lightning feed health is independent of satellite imagery health.

The authenticated EUMDAC search, real product download and decoder have passed end-to-end validation. The multi-product publishing workflow is being validated separately before the map overlay is released.
