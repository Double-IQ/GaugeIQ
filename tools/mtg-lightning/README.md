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
- Output is compact JSON restricted to the latest 60 minutes, including the actual product coverage start/end timestamps.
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
- It preserves the compact JSON schema, 60-minute window, South African publish bounds, BODY/root-dimension handling, scale/offset decoding, fill masking, flash IDs and BLAKE2s source IDs.
- The isolated `.github/workflows/mtg-li-native-validation.yml` workflow compiles with strict warnings and compares native output with the Python reference decoder using generated NetCDF fixtures (6 tests passing).
- The authenticated real-product check downloads an actual EUMETSAT BODY product and compares the complete JSON payload. The native decoder matched the Python reference exactly for a 114-flash sample, including IDs, coordinates, radiance, ordering and millisecond timestamps.
- `.github/workflows/mtg-li-native-cpanel-build.yml` builds an x86_64 runtime on AlmaLinux 8 (glibc 2.28 baseline), bundles non-glibc dependencies and passes an isolated runtime smoke test. The packaged artifact is approximately 5.6 MB; its highest required GLIBC symbol is `GLIBC_2.2.5`.
- The exact packaged artifact was also run against the downloaded real BODY sample with its bundled libraries and no `LD_LIBRARY_PATH`; its complete JSON output matched the Python reference exactly (114 flashes).
- The native decoder is used by the native cPanel worker described below. Both the Python reference and native C decoder use the same rolling 60-minute detection window. The packaged runtime has not yet been run on the actual cPanel account; host ABI/runtime compatibility and real authenticated acquisition remain deployment gates.

## Acquisition and publishing

### cPanel-local native worker (scheduled by the existing satellite prefetch cron)

- `cron/refresh-lightning-native-local.sh` sources the private, ignored `config/observed-feeds.env` file. Required credentials are `EUMDAC_USER` and `EUMDAC_PW`; optionally set `GAUGEIQ_WEATHER_MAP_CACHE` to the same absolute cache root configured in `config/local.php`.
- `.github/workflows/eumdac-linux-cpanel-build.yml` packages the official EUMDAC 4.0.0 Linux standalone client. The executable is vendored under `tools/mtg-lightning/native/linux-x86_64/eumdac`, so the cPanel host does not need Python or pip.
- The native cron entrypoint checks the exact packaged executable path and restores mode 0755 if cPanel archive extraction stripped its execute bit; it reports a distinct error if the executable is actually absent. It then authenticates, searches collection `EO:EUM:DAT:0691` over a bounded 90-minute sensing-time window (up to 12 products) to tolerate delayed catalogue delivery, downloads the bounded product set, extracts archives through `extract_product_archives.php`, then invokes the packaged native decoder. The publisher still rejects source coverage older than 60 minutes; the wider search does not relax publication freshness.
- PHP ZipArchive extraction rejects absolute paths, parent traversal and symlink entries. `publish_local.php` validates the output schema, detection count and 60-minute source freshness window before atomically replacing `storage/weather-map-cache/lightning/latest.json`. Failed extraction, decoding or validation leaves the last known-good cache untouched.
- `tools/observed-feeds/test-lightning-native-cron.sh` tests the EUMDAC auth/search/download orchestration, BODY selection, decoder invocation, staging default and explicit live cache target using mock executables.
- `tests/mtg-li-native-worker.test.php` tests valid extraction, malicious ZIP rejection, fresh payload publication and stale-cache preservation.
- The worker uses an independent kernel-managed lock under `storage/locks`. It is invoked by the existing `cron/prefetch-eumetsat-observations.php` job alongside H60B; no additional cPanel cron entry is required. Its detection payload remains an independent live overlay, not a fabricated hourly raster frame.
- Each run atomically records a bounded status snapshot at `storage/observed-feed-state/lightning-refresh.json` with the last stage, result, timestamp and safe diagnostic message. `public/api/weather-map-lightning.php` exposes this as `native_worker` for diagnosis; credentials and raw command output are never exposed.
- `public/api/weather-map-lightning.php` supports `observed_feeds.lightning.local_only`. The setting defaults to `false`, preserving the existing GitHub fallback. When explicitly enabled after cPanel validation, the API reads only the local JSON cache and fails closed if it is missing or invalid.

The older `refresh_lightning_local.py` worker remains a reference implementation for CI only; it is not part of the cPanel runtime.

### Existing GitHub fallback (retained until cPanel validation)

- `.github/workflows/mtg-lightning-connection-check.yml` validates a single real product and preserves a short-lived sample artifact.
- `.github/workflows/mtg-lightning-publish.yml` remains the current fallback publisher to the dedicated `lightning-data` branch.
- The GitHub workflow and fallback must not be retired until the local worker has passed actual cPanel acquisition, native decoder execution, source freshness, and API parity checks.

The native decoder has passed strict compilation and reference-output parity, including a real 114-flash BODY sample. The cPanel host itself has not yet been validated. See `docs/CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md` for the full staged migration and cutover sequence.
