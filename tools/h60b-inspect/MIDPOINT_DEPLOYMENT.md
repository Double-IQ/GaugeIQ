# GaugeIQ EUMETSAT midpoint deployment

## Production execution: GaugeIQ cPanel server

The hourly `cron/prefetch-eumetsat-observations.php` job is the sole
production orchestrator. It selects the four authoritative synchronised
EUMETSAT cloud/H60B observation timestamps, prepares the observed cloud tiles,
and invokes `tools/h60b-inspect/run_midpoint_local.py` as a local child process
on the same cPanel host.

The local worker:

1. Reads the exact job request written by the PHP cron.
2. Reads the four already-prepared cloud tile trees directly from the local
   GaugeIQ EUMETSAT cache. It does not download cloud tiles again.
3. Fetches only the four matching H-SAF H60B rainfall products directly from
   `ftphsaf.meteoam.it`.
4. Numerically interpolates rainfall in mm/h and motion-interpolates cloud
   tiles using optical flow.
5. Writes the three synthetic midpoint frames into a temporary local folder.
6. Renames the complete package into the local `midpoint-incoming` folder.

The PHP importer validates the request, source cache generations, current
region bounds, exact midpoint timestamps, and complete matching rainfall/cloud
tile footprints. It then copies all seven frames into an immutable generation
and atomically switches the active pointer. If any step fails, the previous
complete animation remains active.

**There is no GitHub Actions processing, SFTP transfer, remote worker, or
GitHub-to-cPanel handoff in the production pipeline.** GitHub Actions remains
limited to code checks and H-SAF sample inspection tests.

## cPanel server configuration

### 1. Python runtime

Create a Python application in cPanel (or use an existing compatible Python
virtual environment) and install the packages listed in
`tools/h60b-inspect/requirements-server.txt` into that environment.

The required packages are NumPy, netCDF4, Rasterio, OpenCV headless, and Pillow.
The environment must be able to read/write the GaugeIQ cache and execute local
Python child processes from PHP.

Set the absolute interpreter path in the existing `weather_map_cache`
configuration array in the server-only `config/local.php` file:

```php
'python_executable' => '/home/CPANEL_USER/virtualenv/APP_PATH/3.XX/bin/python',
```

Replace the example path with the actual interpreter path shown by cPanel.
If omitted, GaugeIQ tries `/usr/bin/python3`.

### 2. H-SAF credentials

Add these server-only values to the returned configuration array in
`config/local.php` (merge them into the existing array; do not replace the
other settings):

```php
'hsaf_ftp' => [
    'user' => 'YOUR_HSAF_FTP_USERNAME',
    'password' => 'YOUR_HSAF_FTP_PASSWORD',
],
```

Keep the file private and outside the public web root where possible. Do not
commit credentials or send them in chat. These are the H-SAF FTP credentials
previously used by the inspection workflow; production now reads them locally
from cPanel.

### 3. Runtime requirements

The PHP hosting environment must permit `proc_open`, and the configured
Python interpreter must be executable by the PHP cron user. The Python
environment must include all packages above. The H-SAF FTP host must be
reachable outbound from the cPanel server.

The worker writes only inside the existing GaugeIQ weather-map cache. It uses
the hourly PHP cron's lock and does not change the browser polling interval or
the 700 ms animation playback interval.

## Verification before activation

After deployment, run the existing hourly prefetch from GaugeIQ Admin and
inspect its server-side diagnostics. A successful production run must show:

- Four genuine, synchronised observation timestamps.
- A local midpoint worker completion for that exact source generation.
- Three synthetic frames with exact 50:50 midpoint timestamps.
- Seven published frames in the active manifest.
- Both rainfall and cloud tiles present for every frame at every expected z2-z4
  tile path.

Until all checks pass, the public API continues serving the previous complete
four-frame or seven-frame generation. Do not treat a CI test as proof that the
cPanel Python runtime or H-SAF FTP connectivity is configured.
