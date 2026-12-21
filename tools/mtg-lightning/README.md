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
- The isolated `.github/workflows/mtg-li-native-validation.yml` workflow compiles with strict warnings and compares native output with the Python reference decoder using generated NetCDF fixtures (6 tests passing).
- The authenticated real-product check downloads an actual EUMETSAT BODY product and compares the complete JSON payload. The native decoder matched the Python reference exactly for a 114-flash sample, including IDs, coordinates, radiance, ordering and millisecond timestamps.
- `.github/workflows/mtg-li-native-cpanel-build.yml` builds an x86_64 runtime on AlmaLinux 8 (glibc 2.28 baseline), bundles non-glibc dependencies and passes an isolated runtime smoke test. The packaged artifact is approximately 5.6 MB; its highest required GLIBC symbol is `GLIBC_2.2.5`.
- The exact packaged artifact was also run against the downloaded real BODY sample with its bundled libraries and no `LD_LIBRARY_PATH`; its complete JSON output matched the Python reference exactly (114 flashes).
- The native implementation is now used by the cPanel-local worker described below. It has **not** been run on the actual cPanel account yet; host ABI/runtime compatibility and real authenticated acquisition remain deployment gates.

## Acquisition and publishing

### cPanel-local worker (implemented; not yet scheduled in production)

- `cron/refresh-lightning-local.sh` sources the private, ignored `config/observed-feeds.env` file and exports its assignments to the worker process. Required names are `EUMDAC_USER` and `EUMDAC_PW`; optionally set `GAUGEIQ_PYTHON` to the selected Python interpreter. It defaults to `storage/observed-feed-staging/lightning`; set `GAUGEIQ_OBSERVED_FEEDS_TARGET=live` only when intentionally publishing to the PHP cache.
- The cron entrypoint prepends the selected interpreter's directory to `PATH`, allowing the `eumdac` console script from that same virtual environment to be found. The worker requires the EUMDAC CLI to be available beside the selected interpreter or elsewhere in `PATH`.
- `tools/mtg-lightning/refresh_lightning_local.py` authenticates with EUMDAC, searches collection `EO:EUM:DAT:0691` for recent products, downloads the bounded product set, safely extracts BODY NetCDF chunks, and runs the packaged native decoder.
- The worker validates the JSON structure, detection count, and source coverage freshness (maximum 45 minutes), then atomically publishes `storage/weather-map-cache/lightning/latest.json`. A failed refresh leaves the last good file untouched.
- The worker uses an independent lock under `storage/locks`; it does not depend on H60B or Satellite View.
- `public/api/weather-map-lightning.php` supports `observed_feeds.lightning.local_only`. The setting defaults to `false`, preserving the existing GitHub fallback. When explicitly enabled after cPanel validation, the API reads only the local JSON cache and fails closed if it is missing or invalid.

### Existing GitHub fallback (retained until cPanel validation)

- `.github/workflows/mtg-lightning-connection-check.yml` validates a single real product and preserves a short-lived sample artifact.
- `.github/workflows/mtg-lightning-publish.yml` remains the current fallback publisher to the dedicated `lightning-data` branch.
- The GitHub workflow and fallback must not be retired until the local worker has passed actual cPanel acquisition, native decoder execution, source freshness, and API parity checks.

The native decoder has passed strict compilation and reference-output parity, including a real 114-flash BODY sample. The cPanel host itself has not yet been validated. See `docs/CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md` for the full staged migration and cutover sequence.
