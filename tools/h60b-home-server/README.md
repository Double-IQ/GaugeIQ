# GaugeIQ home rain server

This is the home-server-only H-SAF H60B acquisition path. It uses the existing
native C NetCDF decoder; it does not use Python and does not expose a service on
the home network. All traffic is outbound: H-SAF FTP retrieval and HTTPS posts
to GaugeIQ cPanel.

## One-time setup

Install the native build and runtime dependencies on Ubuntu:

```bash
sudo apt update
sudo apt install build-essential pkg-config libnetcdf-dev libproj-dev proj-data zlib1g-dev curl jq
```

Copy `.env.example` to `.env`, fill in the H-SAF credentials, GaugeIQ HTTPS
endpoints and a long random shared token. Keep `.env` private:

If the existing `~/GaugeIQ-Rain-Server/.env` already contains the H-SAF
credentials, you can reuse it by invoking the sync script with
`GAUGEIQ_RAIN_SERVER_ENV="$HOME/GaugeIQ-Rain-Server/.env"`. Add the GaugeIQ
endpoint URLs and shared token to that private file rather than duplicating
the H-SAF password.

```bash
chmod 600 tools/h60b-home-server/.env
bash tools/h60b-home-server/build-native-decoder.sh
```

The decoder is compiled locally from `tools/h60b-inspect/native/decode_h60b.c`
against the Ubuntu NetCDF and PROJ libraries. The H60B product filename
(`h60_YYYYMMDD_HHMM_fdk.nc.gz`) is the authoritative observation timestamp.
When a NetCDF file also contains a recognized observation-time attribute or
CF `time` coordinate, the decoder requires an exact match to that filename.
It does not substitute `date_created`, which records file creation rather than
the observation time. This accommodates valid H60B deliveries that do not
expose a separate observation-time field. The decoder also clips points to the
union of configured GaugeIQ map regions so unrelated global rain pixels are
not transferred to cPanel. No Python packages are required.

Run the scripts from a clone of the GaugeIQ repository. To reuse the existing
`~/GaugeIQ-Rain-Server` project directory for downloaded and decoded data, set
`GAUGEIQ_RAIN_DATA_DIR="$HOME/GaugeIQ-Rain-Server"` in the private `.env`.
The scripts create only their own `downloads`, `native` and `state`
subdirectories there; they do not change disk mounts.

On cPanel, add the same shared token to `config/local.php`:

```php
'rain_server_ingest_token' => 'the-same-long-random-token',
```

Do not put the token in a URL, source file, GitHub secret, or public log.

### Cloudflare access

The production host currently presents a browser challenge to raw command-line HTTP clients. Before running the home sync, add a narrowly scoped Cloudflare custom rule for these requests only:

- `/api/weather-map-frames.php` when the query includes `catalogue=1`
- `/api/rain-server-ingest.php`
- `/api/rain-server-timeline.php`
- `/api/rain-server-status.php`

Require the `X-GaugeIQ-Rain-Token` request header to match the shared secret,
then skip only the relevant browser/managed challenge. Do not allowlist the
home server broadly or disable protection for the whole site; each PHP
endpoint independently validates the token at the origin. Failed home-sync phases are reported to `storage/logs/rain-server.log`, including catalogue, H-SAF listing, decoder, upload and timeline-publication failures.

## Synchronization

Run:

```bash
bash tools/h60b-home-server/sync-h60b-to-cpanel.sh
```

The sync does the following:

1. Retrieves GaugeIQ's eligible cloud timestamp catalogue.
2. Lists the registered H-SAF H60B directory in passive FTP mode.
3. Intersects the two catalogues by exact UTC timestamp before downloading.
4. Selects the best available sequence of up to four cloud frames at exactly
   one-hour intervals. The anchor can shift in the available 15-minute increments
   (for example, by 15 or 30 minutes) as new exact matches become available.
5. Downloads only the H60B NetCDF files needed by the selected sequence.
6. Decodes each source locally with the native C decoder and uploads the
   validated native archive to cPanel over outbound HTTPS.
7. Publishes the selected timeline only after the frame uploads have completed, including the exact region bounds used by the native decoder.
8. Reports a failed sync phase to GaugeIQ's visible `storage/logs/rain-server.log`.

Cloud frames without an exact H60B counterpart remain cloud-only. No nearest
time, tolerance, interpolation, rounding or synthetic precipitation frame is
used. A failed transfer leaves the prior cPanel timeline untouched; decoded
local archives and their selected source NetCDF files remain available for retry.
After a successful publication with rain matches, the local cache is pruned to
those selected frames. The current region bounds are saved; if the configured
map region changes, retained source files are decoded again with the new bounds
without downloading the same H60B products again. Cloud-only publication does
not prune the previous last-good rain files.

The script uses a private temporary netrc file for FTP authentication, a local
lock to prevent overlapping runs, and a bounded native archive format already
validated by GaugeIQ. GaugeIQ checks that the published clip bounds still cover
all active map regions before preparing tiles. Upload, publication, consumption
and failure diagnostics are written to `storage/logs/rain-server.log`. It does
not open inbound ports or require router changes.

## Suggested schedule

Run every 30 minutes, aligned with the existing home-server maintenance
schedule. Do not add or alter any cPanel cron job for this component. The
existing cPanel satellite prefetch job consumes the published timeline; it
never performs H60B FTP retrieval or calls the GitHub relay. If no valid
home-server manifest is available, it skips map publication and retains the
last successful animation. The independent lightning schedule remains unchanged.
