# GaugeIQ EUMETSAT midpoint deployment

The midpoint pipeline uses the existing hourly cPanel EUMETSAT prefetch as its
schedule authority. Once four synchronized cloud/H60B observation frames are
prepared, cPanel writes an atomic request to:

`storage/weather-map-cache/eumetsat/midpoint-jobs/location-1.json`

The GitHub Actions workflow runs at 20 minutes past each hour. It connects to
cPanel using pinned-host-key SFTP, reads that request, downloads the four
matching cloud tile folders, fetches the four exact H-SAF H60B NetCDF products,
and builds the three numerical/motion-interpolated midpoints. It uploads the
complete package to:

`storage/weather-map-cache/eumetsat/midpoint-incoming/1/<job-id>/`

The next hourly cPanel prefetch run imports the package before rotating the
ordinary four-frame cache. The importer validates the request identity, current
region, all four source endpoints, exact midpoint timestamps, and matching
rainfall/cloud tile footprints. It copies all seven frames into an immutable
generation and atomically switches the active manifest only after verification.
If any check fails, the previous published generation remains active.

## Required GitHub Actions secrets

The H-SAF credentials already used by the inspection workflow remain:

- `HSAF_FTP_USER`
- `HSAF_FTP_PASSWORD`

Add these six repository secrets under **GaugeIQ → Settings → Secrets and
variables → Actions**:

- `CPANEL_SFTP_HOST` — cPanel server hostname
- `CPANEL_SFTP_PORT` — normally `22`
- `CPANEL_SFTP_USER` — dedicated SFTP account/user
- `CPANEL_SFTP_PRIVATE_KEY` — private key belonging to the authorized public key
- `CPANEL_SFTP_KNOWN_HOSTS` — pinned host-key line for that host/port
- `CPANEL_SFTP_TARGET` — absolute path to the server's
  `storage/weather-map-cache/eumetsat` directory

Use a dedicated key with access limited to the GaugeIQ cache directory. Add the
public key to the cPanel account's authorized SSH keys. Do not disable host-key
verification and do not use an unverified `ssh-keyscan` result as the trust
source. The workflow rejects unknown host keys.

Never paste a private key or password into a chat or commit it to the repository.
The live deployment workflow must not be enabled until these secrets are
configured and a real SFTP transfer has been verified.

## Activation and verification

1. Configure the six SFTP secrets.
2. Run **Build EUMETSAT temporal midpoint frames** manually for location 1.
3. Confirm the workflow uploads a package for the current cPanel job ID.
4. Allow the next hourly cPanel prefetch to import it.
5. Confirm the public frames API returns seven frames and the tile API serves
   both layers for every frame.
6. Confirm playback remains at 700 ms and the three synthetic frames are marked
   as 50:50 interpolated frames.

Until those checks pass, the current complete four-observation animation stays
available and no incomplete midpoint set is published.
