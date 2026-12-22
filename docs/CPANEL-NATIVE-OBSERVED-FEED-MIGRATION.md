# cPanel-native observed-feed migration

## Scope and non-negotiable runtime boundary

Move both observed feeds onto the GaugeIQ cPanel host. GitHub remains source control and release distribution only; GitHub Actions must not acquire, decode, publish, or serve runtime observations after cutover.

- H-SAF H60B: cPanel retrieves native `.nc.gz` products over authenticated FTP using curl, runs the bundled native NetCDF/PROJ decoder, and stores exact-time `GIQH60B1` grids under the existing EUMETSAT cache tree. This path does not require Python.
- EUMETSAT MTG-LI: cPanel authenticates to collection `EO:EUM:DAT:0691`, searches/downloads recent product archives, extracts BODY NetCDF chunks, runs the validated native Linux decoder, and stores the validated compact JSON locally.
- Existing PHP APIs and map rendering remain the consumer contract. Local files are published atomically; incomplete refreshes never replace the last good observation.
- Both pipelines use independent kernel-managed `flock` locks and cron-managed output logs. Locks are released automatically when a worker exits or is terminated, avoiding stale lock directories after a host interruption. Source timestamps are retained in their published metadata; H60B also records `local_published_at`. Neither pipeline depends on the other or on Satellite View cloud imagery.
- Existing GitHub-backed sources remain fallback until cPanel parity, freshness, and stability checks pass. Cutover is an explicit later change, not part of the initial deployment.

## Verified current implementation

### H60B

- `tools/h60b-inspect/native/decode_h60b.c` is the native NetCDF/PROJ/zlib decoder. It reads `rr`, `qind`, `nx`, and `ny`; applies rainfall scale/offset and source missing-value markers; transforms valid wet pixels to WGS84; and writes the same `GIQH60B1` archive format consumed by GaugeIQ.
- `.github/workflows/h60b-native-cpanel-build.yml` builds against AlmaLinux 8 / glibc 2.28, bundles non-glibc runtime libraries, and vendors the executable into `tools/h60b-inspect/native/linux-x86_64` on the PR branch.
- `cron/refresh-h60b-native-local.sh` uses the host's curl command for authenticated passive FTP. It checks the configured H-SAF directory (or the known current-month directory candidates), downloads only the newest source when it changes, invokes the native decoder with the existing 0.2 mm/h threshold, and retains the newest 20 timestamped archives. It defaults to isolated staging; live cache publication requires explicit `GAUGEIQ_OBSERVED_FEEDS_TARGET=live`.
- `tools/observed-feeds/test-h60b-native-cron.sh` uses mock FTP and a mock decoder to test private credential loading, staging defaults, unchanged-source skipping, and explicit live cache selection. It makes no external requests.
- The native H60B worker is not scheduled in production. It has not yet been exercised against the registered H-SAF FTP account or validated for decoder parity against the reference exporter.

### MTG-LI lightning

- `tools/mtg-lightning/decode_lightning.py` is the Python reference decoder. It handles BODY chunks and outputs the API's compact JSON schema.
- `tools/mtg-lightning/native/linux-x86_64` contains the separately validated packaged native decoder runtime. The exact packaged artifact matched the Python reference output for a real authenticated BODY sample (114 flashes). The actual cPanel host has not yet been proven compatible.
- `.github/workflows/mtg-lightning-publish.yml` currently authenticates with EUMDAC 4.0, searches collection `EO:EUM:DAT:0691`, downloads recent products, extracts BODY files, decodes them, and publishes `data/latest.json` to `lightning-data`.
- `tools/mtg-lightning/refresh_lightning_local.py`, invoked by `cron/refresh-lightning-local.sh`, now performs EUMDAC acquisition, safe BODY archive extraction, native decoding, schema/count/freshness validation and atomic publication to `<weather_map_cache>/lightning/latest.json`. The decoded payload retains `generated_at` and source coverage timestamps. `public/api/weather-map-lightning.php` reads this cache when `observed_feeds.lightning.local_only` is true and fails closed if it is missing or invalid; the switch defaults to false. With local-only disabled, the existing GitHub fallback remains.

## cPanel runtime and credential handling

- H60B now has a Python-free acquisition and decoding path: cPanel needs the existing curl, Bash, gzip/zlib-compatible bundled runtime, and the native decoder. Its private environment file uses `HSAF_FTP_USER`, `HSAF_FTP_PASSWORD`, optional `HSAF_FTP_REMOTE_DIR`, and optional `GAUGEIQ_WEATHER_MAP_CACHE`. No secrets are committed or pasted into chat.
- MTG-LI's native lightning decoder is already packaged, but its current acquisition wrapper still calls the EUMDAC 4 Python CLI. That wrapper cannot run on this account because Python is unavailable. The lightning acquisition path must be replaced with a Python-free EUMETSAT API client before this migration can be merged or deployed.
- The legacy shared Python worker files remain reference implementations and CI test fixtures; they are not a valid cPanel deployment prerequisite for this account.
- Production root: `/home/bicheveb/GaugeIQ`; public document root: `/home/bicheveb/GaugeIQ/public`.
- PHP CLI: `/opt/cpanel/ea-php84/root/usr/bin/php`.
- Private config: `config/local.php`; storage remains outside `public/`.
- The native H60B cron worker reads `config/observed-feeds.env`, outside the document root and excluded by `.gitignore`. Keep it private with restrictive permissions (600). It defaults to isolated staging at `storage/observed-feed-staging/h60b`; set `GAUGEIQ_OBSERVED_FEEDS_TARGET=live` only after parity and freshness validation. If `config/local.php` uses a custom `weather_map_cache.directory`, set `GAUGEIQ_WEATHER_MAP_CACHE` to the same absolute path.
- The read-only cPanel diagnostic must not require Python for H60B. The complete observed-feed diagnostic and production cutover remain gated on the replacement MTG-LI acquisition client and real-host tests.

## Runtime preparation

The H60B native worker is designed for this account's cPanel constraints: it does not need Python or Terminal access. Its requirements are the host's Bash, curl, flock, and the bundled Linux x86_64 decoder runtime. The runtime is packaged with the normal GaugeIQ release.

The MTG-LI acquisition wrapper is still based on EUMDAC's Python CLI. It is not deployable on this account yet. Do not create a Python application, add a Python cron job, or switch lightning to local-only. The native lightning decoder itself is already packaged; only product acquisition, archive extraction and orchestration need a Python-free replacement.

The private file `config/observed-feeds.env` is outside the public document root and excluded from Git. For H60B it needs these shell assignments:

```sh
HSAF_FTP_USER='...'
HSAF_FTP_PASSWORD='...'
# Optional if the registered account uses a different product path:
# HSAF_FTP_REMOTE_DIR='/products/h60B/h60_cur_mon_data'
# Optional only when config/local.php uses a custom weather_map_cache.directory:
# GAUGEIQ_WEATHER_MAP_CACHE='/home/bicheveb/custom-weather-cache'
```

Create the file privately with restrictive permissions (600). Never commit real values or send credentials in chat. The native worker uses a temporary private netrc file for curl authentication and removes it when the worker exits.

After a normal GaugeIQ release containing the native H60B runtime is installed, the diagnostic can be run through a temporary cPanel Cron UI entry:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/GaugeIQ/storage/observed-feed-runtime-check.log 2>&1
```

The H60B native runtime smoke and source-parity checks are CI/release gates; the actual cPanel host still needs an isolated staging run before production scheduling.

## Safe delivery sequence

1. Add cPanel workers and isolated tests on this branch; do not alter production APIs or existing cron entries. The native H60B entrypoint is `cron/refresh-h60b-native-local.sh`. The existing MTG-LI entrypoint remains `cron/refresh-lightning-local.sh` until its Python-free acquisition replacement is complete.
2. Validate H60B acquisition, decode, binary header/timestamp, and source parity on cPanel. Publish to a staging subdirectory first.
3. Validate MTG-LI EUMDAC search/download, BODY extraction, native decoder execution and JSON parity on cPanel. Publish to a staging subdirectory first.
4. Promote each independently validated feed to its existing local cache path using atomic rename. H60B writes exact-time files into `storage/weather-map-cache/eumetsat/native/observations`; MTG-LI writes `storage/weather-map-cache/lightning/latest.json`. Continue GitHub fallback during observation.
5. Explicit local-only switches are wired for H60B archive lookup and the MTG-LI API (`observed_feeds.h60b.local_only` and `observed_feeds.lightning.local_only`). Both default to false and must not be enabled until the relevant local feed is validated. H60B fails closed when the exact local observation is missing or invalid; lightning fails closed when the local JSON cache is missing or invalid. Exercise these paths on cPanel before cutover.
6. Only after both pipelines are stable, disable the corresponding GitHub Actions publisher schedules. Do not change the EUMETSAT cloud-image prefetch schedule, cloud processing, Satellite View presentation, or any unrelated feed.
7. Only after the validation gates pass, add independent cPanel Cron UI entries. Invoke each worker through Bash and keep its log under the private GaugeIQ storage directory:

   - H60B command (only after native parity and host validation): `/bin/bash /home/bicheveb/GaugeIQ/cron/refresh-h60b-native-local.sh >> /home/bicheveb/GaugeIQ/storage/h60b-local-refresh.log 2>&1`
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
