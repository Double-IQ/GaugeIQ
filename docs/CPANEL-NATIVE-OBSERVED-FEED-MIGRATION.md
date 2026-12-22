# cPanel-native observed-feed migration

## Scope and non-negotiable runtime boundary

Move both observed feeds onto the GaugeIQ cPanel host. GitHub remains source control and release distribution only; GitHub Actions must not acquire, decode, publish, or serve runtime observations after cutover.

- H-SAF H60B: cPanel retrieves the native `.nc.gz` products matching the four exact UTC hourly cloud-frame timestamps over authenticated FTP using curl, runs the bundled native NetCDF/PROJ decoder, and stores exact-time `GIQH60B1` grids under the existing EUMETSAT cache tree. Missing H60B products disable precipitation only for those frames; they do not block cloud publication. This path does not require Python.
- EUMETSAT MTG-LI: cPanel authenticates to collection `EO:EUM:DAT:0691`, searches/downloads recent product archives, extracts BODY NetCDF chunks, runs the validated native Linux decoder, and stores the validated compact JSON locally.
- Existing PHP APIs and map rendering remain the consumer contract. Local files are published atomically; incomplete refreshes never replace the last good observation.
- Both pipelines use independent kernel-managed `flock` locks and cron-managed output logs. The existing satellite prefetch cron selects the four exact hourly UTC cloud timestamps, invokes both optional workers, then prepares cloud imagery. Each worker failure is isolated and cannot block cloud publication. Locks are released automatically when a worker exits or is terminated. Source timestamps are retained in published metadata; H60B also records `local_published_at`.
- Existing GitHub-backed sources remain fallback until cPanel parity, freshness, and stability checks pass. Cutover is an explicit later change, not part of the initial deployment.

## Verified current implementation

### H60B

- `tools/h60b-inspect/native/decode_h60b.c` is the native NetCDF/PROJ/zlib decoder. It reads `rr`, `qind`, `nx`, and `ny`; applies rainfall scale/offset and source missing-value markers; transforms valid wet pixels to WGS84; and writes the same `GIQH60B1` archive format consumed by GaugeIQ.
- `.github/workflows/h60b-native-cpanel-build.yml` builds against AlmaLinux 8 / glibc 2.28, bundles non-glibc runtime libraries plus `proj-data/proj.db`, and vendors the executable/runtime data into `tools/h60b-inspect/native/linux-x86_64` on the PR branch. The H60B worker exports `PROJ_LIB` and `PROJ_DATA` to use this bundled database without requiring system PROJ data.
- `cron/refresh-h60b-native-local.sh` restores execute permission on the packaged decoder when cPanel extraction has dropped the mode bit (but fails with a distinct path-specific error if the binary is absent), then uses the host's curl command for authenticated passive FTP. It checks the configured H-SAF directory (or the known current-month directory candidates), downloads only products whose native filename timestamps exactly match the four shared hourly frame timestamps, invokes the native decoder with the existing 0.2 mm/h threshold, and retains the newest 20 timestamped archives. It publishes to the live PHP cache by default after the native decoder and archive validator succeed; set `GAUGEIQ_OBSERVED_FEEDS_TARGET=staging` for isolated validation.
- `tools/observed-feeds/test-h60b-native-cron.sh` uses mock FTP and a mock decoder to test private credential loading, live-cache default, explicit staging override, and unchanged-source skipping. It makes no external requests.
- The native H60B worker is invoked by the existing `cron/prefetch-eumetsat-observations.php` job and receives the same exact hourly timestamps as cloud preparation; no additional cPanel cron entry is required. Mocked exact-four-frame acquisition tests pass. Live authenticated H-SAF FTP acquisition on the cPanel host remains to be verified.

### MTG-LI lightning

- `tools/mtg-lightning/native/linux-x86_64` contains the already-validated native lightning decoder. The exact packaged artifact matched the Python reference output for a real authenticated BODY sample (114 flashes).
- `.github/workflows/eumdac-linux-cpanel-build.yml` retrieves the official EUMDAC 4.0.0 Linux standalone package, validates it against the AlmaLinux 8 / glibc 2.28 baseline, bundles any required non-glibc libraries, and vendors it into the native runtime folder on this PR branch. This removes the host-Python dependency from EUMETSAT acquisition.
- `cron/refresh-lightning-native-local.sh` directs PyInstaller's one-file extraction into a private temporary directory under GaugeIQ storage. This avoids cPanel `/tmp` mounts that reject executable shared-library mappings (the `Failed to map segment from shared object` / `libpython` startup failure), and the worker removes that directory on exit. It uses that standalone client to authenticate, search collection `EO:EUM:DAT:0691` over a bounded 90-minute sensing-time window (up to 12 products), download recent products, and invoke the native decoder. The wider acquisition window tolerates delayed catalogue delivery; the PHP publisher still rejects source coverage older than 60 minutes. PHP `ZipArchive` extraction rejects absolute paths, traversal and symlink entries; a separate PHP publisher validates the JSON schema/count/freshness and atomically replaces `latest.json`. The worker atomically records its last result/stage at `storage/observed-feed-state/lightning-refresh.json`, exposed in the lightning API as `native_worker`.
- `tools/mtg-lightning/extract_product_archives.php` and `publish_local.php` are tested by `tests/mtg-li-native-worker.test.php`, including malicious archive rejection and preservation of the last good cache when source coverage is stale.
- `public/api/weather-map-lightning.php` now prefers a valid local MTG-LI payload whenever its source coverage is fresh, even when the file is older than two minutes; it falls back to the existing upstream path when local coverage is stale or absent. The explicit local-only switch remains false by default and still fails closed when enabled. The native lightning worker is invoked by the existing `cron/prefetch-eumetsat-observations.php` job alongside H60B; no additional cPanel cron entry is required. Native worker and cron-wiring CI tests pass. Live EUMDAC acquisition and map rendering on the actual cPanel host remain to be verified.

## cPanel runtime and credential handling

- H60B now has a Python-free acquisition and decoding path: cPanel needs the existing curl, Bash and PHP CLI with zlib; the decoder's zlib and PROJ shared libraries plus PROJ database are bundled in the native runtime. Its private environment file uses `HSAF_FTP_USER`, `HSAF_FTP_PASSWORD`, optional `HSAF_FTP_REMOTE_DIR`, and optional `GAUGEIQ_WEATHER_MAP_CACHE`. No secrets are committed or pasted into chat.
- MTG-LI acquisition now uses the official EUMDAC 4.0.0 standalone Linux client, not a host Python installation. The EUMDAC binary and the native lightning decoder are separate packaged executables. EUMDAC 4.0/API v2 reads `EUMDAC_USER` and `EUMDAC_PW` as the EUMETSAT Data Store User Portal username and password; these are not the legacy API consumer key and consumer secret.
- The older Python worker files remain reference implementations and CI regression fixtures only; neither native cPanel cron entrypoint requires Python.
- Production root: `/home/bicheveb/GaugeIQ`; public document root: `/home/bicheveb/GaugeIQ/public`.
- PHP CLI: `/opt/cpanel/ea-php84/root/usr/bin/php`.
- Private config: `config/local.php`; storage remains outside `public/`.
- Both native cron workers read `config/observed-feeds.env`, outside the document root and excluded by `.gitignore`. Keep it private with restrictive permissions (600). Both workers now publish to their live PHP cache paths by default, after validating each downloaded and decoded payload. Set `GAUGEIQ_OBSERVED_FEEDS_TARGET=staging` when deliberately isolating a host test. Keep the existing GitHub fallback and both `observed_feeds.*.local_only` switches false until real cPanel acquisition, freshness, and decoder parity have been verified. If `config/local.php` uses a custom `weather_map_cache.directory`, set `GAUGEIQ_WEATHER_MAP_CACHE` to the same absolute path.
- The read-only cPanel diagnostic must verify both native executables, their shared-library dependencies, curl, PHP ZipArchive, and private credential presence. Production cutover remains gated on real-host acquisition, freshness and decoder parity tests.

## Runtime preparation

Both native workers are designed for this account's cPanel constraints: neither requires a host Python installation or interactive Terminal access.

Required host capabilities:
- Bash, curl, flock, date and standard file utilities.
- PHP 8.4 CLI with the ZipArchive and zlib extensions for safe MTG-LI ZIP extraction, H60B archive validation and cache publication.
- Linux x86_64 with glibc 2.28 or newer for the bundled H60B decoder, EUMDAC standalone client and existing MTG-LI decoder. The H60B package includes its PROJ database, so a host PROJ installation/data package is not required.
- Writable private GaugeIQ storage outside the public document root.

The private file `config/observed-feeds.env` is outside the public document root and excluded from Git. It contains only these private assignments:

```sh
HSAF_FTP_USER='...'
HSAF_FTP_PASSWORD='...'
EUMDAC_USER='...'
EUMDAC_PW='...'
# Optional if the registered H-SAF account uses a different product path:
# HSAF_FTP_REMOTE_DIR='/products/h60B/h60_cur_mon_data'
# Optional only when config/local.php uses a custom weather_map_cache.directory:
# GAUGEIQ_WEATHER_MAP_CACHE='/home/bicheveb/custom-weather-cache'
# Optional if the host's PHP 8.4 CLI is installed elsewhere:
# GAUGEIQ_PHP_BIN='/opt/cpanel/ea-php84/root/usr/bin/php'
```

Create the file privately with restrictive permissions (600). Never commit real values or send credentials in chat. The H60B worker creates a temporary private netrc file for curl authentication and removes it when the worker exits. The MTG-LI worker stores EUMDAC's authentication state under private `storage/observed-feed-state/eumdac` and its one-file runtime extraction under a per-run private `storage/.lightning-refresh.*/pyinstaller-tmp` directory; it no longer relies on `/tmp` being executable.

After a normal GaugeIQ release containing both native runtimes is installed, the diagnostic can be run through a temporary cPanel Cron UI entry:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/GaugeIQ/storage/observed-feed-runtime-check.log 2>&1
```

The real cPanel host still needs acquisition, freshness and decoder-parity validation against the registered H-SAF and EUMETSAT accounts. The worker's default live destination is used only after its own per-run validation succeeds; use `GAUGEIQ_OBSERVED_FEEDS_TARGET=staging` while validating host credentials or decoder parity. Do not create a Python application.

## Safe delivery sequence

1. The native entrypoints are `cron/refresh-h60b-native-local.sh` and `cron/refresh-lightning-native-local.sh`. Each run validates its acquired/decoded output before atomic publication; use `GAUGEIQ_OBSERVED_FEEDS_TARGET=staging` to isolate initial host tests.
2. Validate H60B acquisition, decode, binary header/timestamp, and source parity on cPanel. Confirm exact-time archives are written under `storage/weather-map-cache/native/observations`.
3. Validate MTG-LI EUMDAC search/download, BODY extraction, native decoder execution and JSON parity on cPanel. Confirm `latest.json` is written under `storage/weather-map-cache/lightning`.
4. Both workers default to their existing live PHP cache paths after successful per-run validation. Continue GitHub fallback during observation.
5. Explicit local-only switches are wired for H60B archive lookup and the MTG-LI API (`observed_feeds.h60b.local_only` and `observed_feeds.lightning.local_only`). Both default to false and must not be enabled until the relevant local feed is validated. H60B fails closed when the exact local observation is missing or invalid; lightning fails closed when the local JSON cache is missing or invalid. Exercise these paths on cPanel before cutover.
6. Only after both pipelines are stable, disable the corresponding GitHub Actions publisher schedules. Do not change the EUMETSAT cloud-image prefetch schedule, cloud processing, Satellite View presentation, or any unrelated feed.
7. The existing cPanel Cron UI entries for `cron/check-pressure.php` and `cron/prefetch-eumetsat-observations.php` now invoke their respective native workers through Bash. Do not add duplicate worker cron entries. Worker stdout/stderr is forwarded into the parent cron log.

   The existing EUMETSAT prefetch job controls both optional native-feed refreshes and cloud-frame preparation. Both optional workers run in the same job; H60B is matched against the four exact hourly frame timestamps. Do not add separate lightning or H60B cron entries. The cloud-image :09/:39 cadence is unchanged.

## Feed-by-feed rollback

Rollback must remain independent for H60B and MTG-LI; a problem in one feed must not require reverting the other.

1. In `config/local.php`, set only the affected feed's `observed_feeds.<feed>.local_only` value back to `false` (`h60b` or `lightning`). This restores that feed's existing GitHub-backed fallback without changing the other feed's mode.
2. If the local worker itself is failing repeatedly, disable only its corresponding cPanel Cron UI entry. Do not remove the private environment file, EUMDAC authentication state, local cache, or diagnostic output during incident triage.
3. Confirm the affected public API/prefetch path is again serving the existing fallback and check its feed freshness/status before considering the rollback complete.
4. Keep the GitHub publisher workflow enabled until the relevant local feed has passed its agreed observation period. If that workflow has already been retired, restore its schedule before relying on GitHub fallback.
5. Preserve the last local payload and cron logs for diagnosis. Do not delete cache contents as part of rollback; cleanup is a separate, deliberate maintenance action.

A rollback of one feed does not imply rollback of the other. Do not change Satellite View cloud imagery, its existing cron cadence, or unrelated application settings during this procedure.

## Acceptance criteria

- No feed runtime request, acquisition, decode, or publication depends on GitHub Actions or GitHub data branches after cutover.
- Each feed has its own non-overlapping worker, source timestamp, visible success/failure output for cron logs, and bounded retention. H60B additionally records its local publication timestamp.
- A failed or partial download/decode never overwrites the last known-good local payload.
- H60B exact observation timestamps, native grid values, quality filter and 0.2 mm/h threshold remain unchanged.
- MTG-LI payload schema, BODY-only selection, rolling 60-minute detection window, South African publish bounds and detection identity remain unchanged.
- Existing cloud imagery, its :09/:39 cPanel cadence, map appearance, user data and database remain untouched.
