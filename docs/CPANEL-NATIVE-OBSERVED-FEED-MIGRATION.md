# cPanel-native observed-feed migration

## Scope and non-negotiable runtime boundary

Move both observed feeds onto the GaugeIQ cPanel host. GitHub remains source control and release distribution only; GitHub Actions must not acquire, decode, publish, or serve runtime observations after cutover.

- H-SAF H60B: cPanel retrieves native `.nc.gz` products over FTP, runs the existing NetCDF/pyproj exporter, and stores the exact-time `GIQH60B1` grids under the existing EUMETSAT cache tree.
- EUMETSAT MTG-LI: cPanel authenticates to collection `EO:EUM:DAT:0691`, searches/downloads recent product archives, extracts BODY NetCDF chunks, runs the validated native Linux decoder, and stores the validated compact JSON locally.
- Existing PHP APIs and map rendering remain the consumer contract. Local files are published atomically; incomplete refreshes never replace the last good observation.
- Both pipelines use independent kernel-managed `flock` locks and cron-managed output logs. Locks are released automatically when a worker exits or is terminated, avoiding stale lock directories after a host interruption. Source timestamps are retained in their published metadata; H60B also records `local_published_at`. Neither pipeline depends on the other or on Satellite View cloud imagery.
- Existing GitHub-backed sources remain fallback until cPanel parity, freshness, and stability checks pass. Cutover is an explicit later change, not part of the initial deployment.

## Verified current implementation

### H60B

- `tools/h60b-inspect/fetch_h60b_sample.py` already discovers the H-SAF FTP product directory and downloads newest `.nc.gz` files using `HSAF_FTP_USER` and `HSAF_FTP_PASSWORD`.
- `tools/h60b-inspect/export_h60b_native_grid.py` already decodes `rr` and `qind`, applies the 0.2 mm/h threshold, geolocates native pixel centres, and writes the compact `GIQH60B1` archive format.
- `tools/h60b-inspect/refresh_h60b_local.py`, invoked by `cron/refresh-h60b-local.sh`, now performs the cPanel acquisition/export/validation/publication cycle. It atomically writes exact-time files to `<weather_map_cache>/eumetsat/native/observations` and retains the newest 20 observations by default. It records `local_published_at` in `latest.json`. `app/H60BNativeGridArchive.php` reads those files first; when `observed_feeds.h60b.local_only` is true, a missing or invalid exact-time file returns unavailable without invoking the GitHub downloader. The switch defaults to false.
- `.github/workflows/h60b-inspect.yml` currently performs acquisition, decode, validation and publication to `h60b-data` every 30 minutes. That workflow must be retired from runtime only after local parity is established.

### MTG-LI lightning

- `tools/mtg-lightning/decode_lightning.py` is the Python reference decoder. It handles BODY chunks and outputs the API's compact JSON schema.
- `tools/mtg-lightning/native/linux-x86_64` contains the separately validated packaged native decoder runtime. The exact packaged artifact matched the Python reference output for a real authenticated BODY sample (114 flashes). The actual cPanel host has not yet been proven compatible.
- `.github/workflows/mtg-lightning-publish.yml` currently authenticates with EUMDAC 4.0, searches collection `EO:EUM:DAT:0691`, downloads recent products, extracts BODY files, decodes them, and publishes `data/latest.json` to `lightning-data`.
- `tools/mtg-lightning/refresh_lightning_local.py`, invoked by `cron/refresh-lightning-local.sh`, now performs EUMDAC acquisition, safe BODY archive extraction, native decoding, schema/count/freshness validation and atomic publication to `<weather_map_cache>/lightning/latest.json`. The decoded payload retains `generated_at` and source coverage timestamps. `public/api/weather-map-lightning.php` reads this cache when `observed_feeds.lightning.local_only` is true and fails closed if it is missing or invalid; the switch defaults to false. With local-only disabled, the existing GitHub fallback remains.

## cPanel runtime and credential handling

- The tracked `requirements-observed-feeds.txt` file defines the one shared environment's packages (`eumdac==4.0.0`, `numpy`, `netCDF4`, and `pyproj`). The isolated shell integration test `tools/observed-feeds/test-cron-python-path.sh` exercises both cron entrypoints against a disposable fake virtual environment. It verifies that private settings are exported, that a console script beside the selected Python interpreter is discoverable, that overlapping runs skip safely, and that genuine worker failures retain their non-zero exit status; it uses no real credentials or source requests.

- Production root: `/home/bicheveb/GaugeIQ`; public document root: `/home/bicheveb/GaugeIQ/public`.
- PHP CLI: `/opt/cpanel/ea-php84/root/usr/bin/php`.
- Private config: `config/local.php`; storage remains outside `public/`.
- Do not commit credentials, print credential values, or ask the account owner to paste secrets into chat. The new cron entrypoints read `config/observed-feeds.env`, which is outside the document root and excluded by `.gitignore`. It contains only private shell assignments for `HSAF_FTP_USER`, `HSAF_FTP_PASSWORD`, `EUMDAC_USER`, `EUMDAC_PW`, optionally `GAUGEIQ_PYTHON` (the selected Python interpreter), and optionally `GAUGEIQ_WEATHER_MAP_CACHE` (an absolute cache-root override). The file must be created privately on cPanel with restrictive permissions (use mode `600`); no values belong in this repository. The cron entrypoints export the sourced assignments to child processes, resolve the configured Python executable, and prepend its directory to `PATH`. **They default to isolated staging** at `$ROOT/storage/observed-feed-staging/h60b` and `$ROOT/storage/observed-feed-staging/lightning`. This is intentional: H60B's existing prefetch reads local archives before consulting GitHub, and the lightning API may consume a fresh local cache even while local-only is false. Therefore, a test refresh must not silently populate either live cache. Set `GAUGEIQ_OBSERVED_FEEDS_TARGET=live` only after explicit promotion approval; in live mode the workers publish beneath `$ROOT/storage/weather-map-cache`. If `config/local.php` sets a custom `weather_map_cache.directory`, set `GAUGEIQ_WEATHER_MAP_CACHE` to that same absolute path so the workers and PHP consumers share the identical cache root. The diagnostic verifies that the configured cache root is absolute. This is important when Python and the EUMDAC console script are installed in the same virtual environment. The lightning worker requires the `eumdac` command to be available beside that interpreter or elsewhere in `PATH`. Use shell-quoted values in this file if a password contains spaces or shell metacharacters. The read-only diagnostic checks for required variable names without printing any values.
- The read-only diagnostic at `tools/observed-feeds/check-cpanel-runtime.sh` checks architecture/glibc, the packaged MTG-LI decoder's presence/executable bit and shared-library resolution, the selected Python runtime and H60B/EUMDAC dependencies, EUMDAC CLI discovery, PHP CLI/extensions, storage write access, `flock`, cache-root validity, and presence/permissions of the private environment file. It does not download products, execute the native decoder, decode live feeds, alter caches, or modify production data. The diagnostic and both worker entrypoints are included in the normal production release package; CI checks that they survive the release packaging exclusions.

### Python environment preparation

Use one dedicated Python virtual environment for both workers. Keep it outside the public document root; it may be outside the application repository as well. Use the Python version supported by the cPanel host and confirm the native decoder's x86_64 Linux runtime is compatible before enabling the lightning worker.

**Important for this account:** the owner does not have cPanel Terminal access. Do not make deployment depend on running shell commands interactively. First check whether cPanel exposes **Setup Python App** (or an equivalent Python application manager). If it does, create a private application/environment outside `public_html`, select a Python version supported by the host, and set its requirements-file field to the repository's `requirements-observed-feeds.txt` file (use `/home/bicheveb/GaugeIQ/requirements-observed-feeds.txt` if the interface requires an absolute path). Then set `GAUGEIQ_PYTHON` to the environment's exact `bin/python` path. The repository's read-only runtime diagnostic can be run later through a temporary, manually-triggered cPanel Cron UI entry; it is not a permanent scheduled job. Because these shell files are stored as ordinary repository files rather than relying on executable permission bits, invoke them explicitly through Bash. For the diagnostic, the cPanel Cron UI command is:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/GaugeIQ/storage/observed-feed-runtime-check.log 2>&1
```

Remove this temporary diagnostic entry after reviewing its log.

After the Python environment is installed and the package has been updated, run the separate native-decoder smoke test once:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/mtg-lightning/native/linux-x86_64/verify-runtime.sh >> /home/bicheveb/GaugeIQ/storage/mtg-li-native-runtime-check.log 2>&1
```

This creates an empty temporary input folder, verifies the bundled decoder can execute on the host, and removes the temporary folder. It does not read or alter production lightning data. A passing smoke test is still not a substitute for the later real BODY NetCDF parity test.

If the hosting account has neither Terminal nor a Python application manager capable of creating a virtual environment and installing these packages, stop at this gate and ask the hosting provider to provision the environment or enable the feature. Do not install into system Python, improvise a public web installer, or enable either production worker without the required runtime.

For hosts where shell access is available, the equivalent setup is:

```sh
python3 -m venv /home/bicheveb/venvs/gaugeiq-observed-feeds
/home/bicheveb/venvs/gaugeiq-observed-feeds/bin/python -m pip install --upgrade pip
/home/bicheveb/venvs/gaugeiq-observed-feeds/bin/python -m pip install -r /home/bicheveb/GaugeIQ/requirements-observed-feeds.txt
```

Set `GAUGEIQ_PYTHON` in the private environment file to the absolute path of that environment's `bin/python`. The worker prepends the interpreter's directory to `PATH`, so the `eumdac` console script installed by the same pip environment is used. Do not install packages into cPanel's system Python. Run the read-only diagnostic after creating the environment; it should report the selected interpreter, importable modules, and EUMDAC command.

The private environment file uses shell assignment syntax (quote values containing spaces or shell metacharacters):

```sh
HSAF_FTP_USER='...'
HSAF_FTP_PASSWORD='...'
EUMDAC_USER='...'
EUMDAC_PW='...'
GAUGEIQ_PYTHON='/home/bicheveb/venvs/gaugeiq-observed-feeds/bin/python'
# Uncomment only when config/local.php uses a non-default weather_map_cache.directory,
# and replace this with that exact absolute directory.
# GAUGEIQ_WEATHER_MAP_CACHE='/home/bicheveb/custom-weather-cache'
```

Create the file on the host with mode `600`. The placeholders above are documentation only; never commit real values or send them in chat.

## Safe delivery sequence

1. Add cPanel workers and isolated tests on this branch; do not alter production APIs or existing cron entries. The initial worker entrypoints are `cron/refresh-h60b-local.sh` and `cron/refresh-lightning-local.sh`.
2. Validate H60B acquisition, decode, binary header/timestamp, and source parity on cPanel. Publish to a staging subdirectory first.
3. Validate MTG-LI EUMDAC search/download, BODY extraction, native decoder execution and JSON parity on cPanel. Publish to a staging subdirectory first.
4. Promote each independently validated feed to its existing local cache path using atomic rename. H60B writes exact-time files into `storage/weather-map-cache/eumetsat/native/observations`; MTG-LI writes `storage/weather-map-cache/lightning/latest.json`. Continue GitHub fallback during observation.
5. Explicit local-only switches are wired for H60B archive lookup and the MTG-LI API (`observed_feeds.h60b.local_only` and `observed_feeds.lightning.local_only`). Both default to false and must not be enabled until the relevant local feed is validated. H60B fails closed when the exact local observation is missing or invalid; lightning fails closed when the local JSON cache is missing or invalid. Exercise these paths on cPanel before cutover.
6. Only after both pipelines are stable, disable the corresponding GitHub Actions publisher schedules. Do not change the EUMETSAT cloud-image prefetch schedule, cloud processing, Satellite View presentation, or any unrelated feed.
7. Only after the validation gates pass, add independent cPanel Cron UI entries. Invoke each worker through Bash and keep its log under the private GaugeIQ storage directory:

   - H60B command: `/bin/bash /home/bicheveb/GaugeIQ/cron/refresh-h60b-local.sh >> /home/bicheveb/GaugeIQ/storage/h60b-local-refresh.log 2>&1`
   - MTG-LI command: `/bin/bash /home/bicheveb/GaugeIQ/cron/refresh-lightning-local.sh >> /home/bicheveb/GaugeIQ/storage/lightning-local-refresh.log 2>&1`

   Choose each schedule only after the real cPanel run establishes source update cadence and execution duration; do not copy or alter the existing EUMETSAT cloud-image :09/:39 schedule. No cron changes are required to review this development work.

## Feed-by-feed rollback

Rollback must remain independent for H60B and MTG-LI; a problem in one feed must not require reverting the other.

1. In `config/local.php`, set only the affected feed's `observed_feeds.<feed>.local_only` value back to `false` (`h60b` or `lightning`). This restores that feed's existing GitHub-backed fallback without changing the other feed's mode.
2. If the local worker itself is failing repeatedly, disable only its corresponding cPanel Cron UI entry. Do not remove the private environment file, virtual environment, local cache, or diagnostic output during incident triage.
3. Confirm the affected public API/prefetch path is again serving the existing fallback and check its feed freshness/status before considering the rollback complete.
4. Keep the GitHub publisher workflow enabled until the relevant local feed has passed its agreed observation period. If that workflow has already been retired, restore its schedule before relying on GitHub fallback.
5. Preserve the last local payload and cron logs for diagnosis. Do not delete cache contents as part of rollback; cleanup is a separate, deliberate maintenance action.

A rollback of one feed does not imply rollback of the other. Do not change Satellite View cloud imagery, its existing cron cadence, or unrelated application settings during this procedure.

## Acceptance criteria

- No feed runtime request, acquisition, decode, or publication depends on GitHub Actions or GitHub data branches after cutover.
- Each feed has its own non-overlapping worker, source timestamp, visible success/failure output for cron logs, and bounded retention. H60B additionally records its local publication timestamp.
- A failed or partial download/decode never overwrites the last known-good local payload.
- H60B exact observation timestamps, native grid values, quality filter and 0.2 mm/h threshold remain unchanged.
- MTG-LI payload schema, BODY-only selection, 30-minute window, South African publish bounds and detection identity remain unchanged.
- Existing cloud imagery, its :09/:39 cPanel cadence, map appearance, user data and database remain untouched.
