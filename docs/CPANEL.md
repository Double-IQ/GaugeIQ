# GaugeIQ on cPanel

This guide is for a normal cPanel hosting account with PHP, Composer or SSH, SQLite, and cron support. GaugeIQ can also use MySQL/MariaDB when configured by the installer or local configuration.

## 1. Keep the application outside the public web root

The safest layout is:

```
/home/ACCOUNT/GaugeIQ/
    app/
    bin/
    config/
    cron/
    database/
    public/
    vendor/
    storage/
```

Only `GaugeIQ/public/` should be the website document root.

Do **not** point a domain or subdomain at the GaugeIQ project root. If the project root is publicly accessible, files such as `config/local.php`, the SQLite database, and PHP source outside `public/` could become exposed.

If cPanel allows you to choose the document root, use:

```
/home/ACCOUNT/GaugeIQ/public
```

## 2. Upload GaugeIQ

Upload the repository to a directory outside `public_html` when possible, for example:

```
/home/ACCOUNT/GaugeIQ
```

If your domain's document root is already configured as `/home/ACCOUNT/GaugeIQ/public`, no files need to be copied into `public_html`.

## 3. Create the local configuration

Copy:

```
config/config.example.php
```

to:

```
config/local.php
```

Edit `config/local.php` and set:

- `app.base_url` to the exact HTTPS URL where GaugeIQ will run.
- `pressure.latitude` and `pressure.longitude` to the monitoring location.
- `pressure.location_name` to the displayed location name.
- `pressure.threshold_hpa` to the pressure-change threshold.
- `push.subject` to a stable contact address or HTTPS URL.

Leave the VAPID keys empty until they are generated.

**Never put `local.php` inside `public/`.**

## 4. Install Composer dependencies

From the GaugeIQ project root:

```
composer install --no-dev --optimize-autoloader
```

If Composer is not available as `composer`, use the Composer command supplied by your hosting provider or cPanel Terminal.

## 5. Create the SQLite database

Run:

```
php database/migrate.php
```

This creates:

```
storage/gaugeiq.sqlite
```

The PHP process needs write access to the `storage/` directory. GaugeIQ also creates `storage/weather-map-cache/` for the shared Open-Meteo map range cache; keep this directory writable by PHP and outside the public web root. The cache is bounded to 256 MiB by default and evicts least-recently-used range blocks when full.

## 6. Generate VAPID keys

Run:

```
php bin/generate-vapid.php
```

Copy the generated `public_key` and `private_key` into `config/local.php`.

Generate these keys once. Do not regenerate them during normal updates, because existing browser subscriptions depend on the same VAPID identity.

## 7. Check the server

Run:

```
php bin/check-requirements.php
```

The required PHP extensions are:

- `pdo_sqlite`
- `curl`
- `mbstring`
- `openssl`

Fix any `MISSING` result before continuing.

## 8. Configure the monitoring cron job

Keep the main monitoring job running every 15 minutes:

```
php /home/ACCOUNT/GaugeIQ/cron/check-pressure.php
```

Use the PHP CLI binary supplied by your host if cPanel requires an absolute executable path. The main job handles pressure monitoring, alerts, Moon & Tide snapshots, and the other lightweight scheduled weather checks.

## 9. Configure the independent EUMETSAT prefetch worker

EUMETSAT satellite-frame downloads and image processing run as a separate PHP CLI cron job. This keeps that heavier workload out of the main monitoring process.

In **cPanel → Cron Jobs**, add a second cron entry with this schedule:

- Minute: `0`
- Hour: `*`
- Day: `*`
- Month: `*`
- Weekday: `*`

Command:

```
php /home/ACCOUNT/GaugeIQ/cron/prefetch-eumetsat-observations.php
```

Replace `php` with the PHP 8.4 CLI executable path supplied by your host if needed. For example, use the same PHP CLI binary as the existing monitoring cron.

This worker:
- Checks for new EUMETSAT observations once per hour and prepares the available observed satellite frames. The frame selector still prefers approximately 30-minute-spaced observations when available, with the existing hourly fallback.
- Uses a lock to prevent overlapping runs.
- Writes progress/status for the dashboard to read.
- Publishes prepared cache files only through the existing frame-preparation logic, preserving the previous complete set if a run fails.

**Do not run this script through a browser URL.** It is a server-side CLI job. Keep the existing monitoring cron in place; the new entry is an additional scheduled job, not a replacement.
## 10. Connect the iPhone

1. Open GaugeIQ in Safari over HTTPS.
2. Add it to the Home Screen.
3. Open the Home Screen version of GaugeIQ.
4. Tap **Enable alerts**.
5. Allow notifications when iOS asks.

The browser subscription is then saved in GaugeIQ's SQLite database.

## 11. Configure weather alerts

After installation, open:

```
https://YOUR-GAUGЕIQ-URL/alerts.php
```

Create the alerts you want GaugeIQ to evaluate. Examples include:

- Pressure changing by 3 hPa or more
- Humidity rising above 75%
- Wind speed rising above 40 km/h
- Wind direction changing by 45°
- Wind arriving from NW through N while wind speed is at least 40 km/h

The alert cooldown is per rule. It prevents the same rule from generating a notification on every cron run while its condition remains active.

## 12. Test Web Push from the server

After the iPhone has enabled alerts, run:

```
php bin/test-push.php
```

You should see a message such as:

```
GaugeIQ test alert sent to 1 device(s).
```

The test command is deliberately server-side. GaugeIQ does not expose a public test-push endpoint that an anonymous visitor could use to trigger notifications to every registered device.

## 13. Production updates

Open **Administration → Software updates** while signed in as an administrator. The installer checks the latest stable GitHub release and requires both the release ZIP and its SHA-256 checksum.

Before changing application files, it:
- Downloads the release and verifies the SHA-256 checksum.
- Rejects unsafe ZIP paths, symbolic links, invalid PHP syntax, and a package/version mismatch.
- Stages the package and keeps temporary rollback copies and a transaction journal under `storage/update-work/` only while the update is running.
- Preserves `config/local.php`, `config/observed-feeds.env`, `config/installed.lock`, and the complete `storage/` directory.
- Activates files individually with same-directory atomic renames; it never removes or swaps the live `public/` directory.
- Removes retired updater files from older installations as part of the same transaction.
- Restores the original files if an installation operation fails. Temporary package, staging, rollback, journal, and abandoned per-file temporary files are deleted after success or successful rollback. If the process is interrupted, the next updater run rolls back the incomplete transaction before starting another update; recovery data is retained only if rollback itself cannot complete.

The Administration → Software updates screen supports a manual install. Automatic installation is handled separately by `cron/update-release.php`; retain/configure its cPanel cron entry at the established 15-minute interval. It respects the existing `automatic_release_updates` setting (missing setting means enabled). Both paths use the same checksum validation and transactional installer. The updater requires PHP cURL and ZIP extensions and write access to the GaugeIQ application files and `storage/` directory. Weather monitoring, satellite prefetching, and notification cron jobs remain independent and are not changed by software updates.

## Security rules

- Use HTTPS.
- Keep config/, app/, database/, cron/, bin/, storage/, and vendor/ outside the document root.
- Never commit config/local.php.
- Never publish the VAPID private key.
- Do not make storage/ publicly accessible.
- Do not expose a public endpoint that can send arbitrary push notifications.
- Treat release ZIP files and their SHA-256 checksum as a matched pair.
- Never replace config/local.php or persistent storage during an update.
