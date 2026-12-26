# GaugeIQ

GaugeIQ is a mobile-first Progressive Web App for monitoring atmospheric pressure, humidity, and wind, with configurable server-side alerts delivered to supported devices.

## Install GaugeIQ

[![Install GaugeIQ](https://img.shields.io/badge/Install-GaugeIQ-0b8f6a?style=for-the-badge&logo=pwa&logoColor=white)](https://weather.bichet.co.za)

Open GaugeIQ on the device you want to install it on, then follow the platform-specific steps below. The button opens GaugeIQ; the device's browser completes installation after you confirm. This installs the web app when the browser offers its PWA installer, rather than deliberately creating a plain bookmark shortcut.

### Android (Chrome recommended)

1. Open [GaugeIQ](https://weather.bichet.co.za) in **Google Chrome on Android**.
2. Tap **Install** in GaugeIQ's header. If Chrome provides its native installation prompt, review it and tap **Install**.
3. If the in-page button shows instructions instead, open Chrome's **⋮** menu and choose **Install app** if that option is available.
4. Launch GaugeIQ from the installed app icon. It should open in its own standalone window. If Chrome only offers **Add to Home screen** and does not offer **Install app**, don't use that option if you specifically want the installed PWA experience.

**Samsung Internet users:** use Google Chrome to install GaugeIQ instead. Samsung Internet has a reported issue where its generated PWA installation wrapper can trigger Google Play Protect's “built for an older version of Android” warning. GaugeIQ's Install button will not invoke Samsung Internet's native install prompt; it will show guidance to install through Chrome. This avoids the affected installation path rather than disabling or bypassing Android security checks.

### iPhone and iPad (Safari)

1. Open [GaugeIQ](https://weather.bichet.co.za) in **Safari**. Apple's installation flow does not expose Chrome-style automatic install prompts.
2. Tap **Share**.
3. Choose **Add to Home Screen**. If the **Open as Web App** option appears, make sure it is enabled.
4. Tap **Add**, then launch GaugeIQ from its new Home Screen icon. It should open as a web app rather than in a Safari tab.
5. Once GaugeIQ is running as an installed app, tap **Enable alerts** and allow notifications when prompted. Web Push on iPhone/iPad requires the web app to be added to the Home Screen and a supported iOS/iPadOS version.

The browser or operating system may require confirmation; websites cannot silently install an app. GaugeIQ changes the header button from **Install** to **Enable alerts** when it detects that it is running in standalone app mode.

## Architecture

- PHP 8.2+ backend
- SQLite or MySQL/MariaDB storage
- Open-Meteo weather data for atmospheric pressure
- Web Push subscriptions for browser notifications
- VAPID authentication for server-to-device push
- Server-side cron job for reliable background checking
- Installable PWA for iPhone Safari

## First setup

Production release packages are designed for:

**Upload → open GaugeIQ → follow the installer → done.**

The /install/ wizard can create the initial configuration, initialize the database, generate VAPID credentials, and set the monitoring location. Release packages include Composer's production dependencies in vendor/, so a normal release installation does not require Composer.

For source/development installations, Composer and the migration tools can still be used manually.

For a detailed cPanel deployment, see docs/CPANEL.md.
## iPhone notifications

On iPhone and iPad, Web Push is supported for web apps that have been added to the Home Screen. Notification permission must be requested from a direct user interaction such as tapping GaugeIQ's alert button.

## Weather alerts

GaugeIQ stores each weather observation and evaluates saved alert rules during the server-side cron run. Rules currently support:

- Pressure changes, rising above a value, or falling below a value
- Humidity changes, rising above a value, or falling below a value
- Wind-speed changes, rising above a value, or falling below a value
- Wind-direction changes by a configurable number of degrees
- Wind arriving from a specific compass direction
- Combined minimum wind speed plus a direction range, including ranges that cross north such as NW → N

Each rule can be enabled or disabled and has its own notification cooldown. Triggered rules are recorded in the alert-event table so notification history can be expanded in the dashboard later.

### Daily forecast notification

Admin includes an optional daily forecast notification with a configurable local time and three selectable categories: rain, strong winds, and severe weather. It uses the existing push subscriptions and the daily forecast from Open-Meteo. Rain is flagged at a forecast precipitation probability of at least 50% or a daily precipitation total of at least 1 mm; strong wind is flagged at a daily maximum wind speed of 40 km/h or gusts of 60 km/h; severe weather includes heavy precipitation, violent showers, heavy snow, thunderstorms, or gusts of at least 70 km/h. If multiple selected categories match, GaugeIQ sends them together in one daily notification.

The existing 30-minute monitoring cron checks the chosen time and sends on the first run at or after that time, normally within 30 minutes. It evaluates at most once per local date and skips the alert if the scheduled time was missed by more than one hour. This feature is opt-in and does not change the existing immediate alert rules.

For installations that have not created custom rules yet, the original pressure-threshold configuration remains available as a compatibility fallback.

Expired push subscriptions are removed automatically when the push service reports them as gone.

## Testing push notifications

After an iPhone has enabled alerts, test the real server-to-device push path from the server:

```bash
php bin/test-push.php
```

GaugeIQ intentionally does not expose a public test-push endpoint. A public endpoint could allow an anonymous visitor to trigger notifications to every registered device.

## Server requirements

The current Web Push library requires PHP 8.2+ plus the `curl`, `mbstring`, and `openssl` extensions. SQLite support through `pdo_sqlite` is also required. `bcmath` or `gmp` can improve performance but are optional.

## Security model

The application is designed so that the project root is not the web root. Only `public/` should be publicly served. Configuration, application classes, cron scripts, Composer dependencies, and the SQLite database remain outside the public document root.

The public web root also sends basic browser security headers and disables directory listings.

## Easy installation

A first-run installer is available at `/install/`. It can create the initial configuration, initialize the database, generate VAPID credentials, and set the monitoring location.

The installer supports:

- SQLite storage, created automatically during installation
- Browser location permission for easy coordinate setup

The installer locks itself after successful installation.

Production release packages bundle Composer dependencies, including vendor/, so non-technical cPanel users do not need to install Composer. The first-run installer uses SQLite only and enables the standard pressure, humidity, and wind monitoring defaults without asking users to configure those options.

## Alert settings

The browser settings page is available at `/alerts.php`. It provides a mobile-friendly interface for creating, enabling, disabling, and deleting alert rules. Direction values are stored as degrees internally so the alert engine can handle the 0°/360° boundary correctly.

## Historical weather and unified timeline

GaugeIQ keeps live readings and Open-Meteo historical weather in the server-side readings database. Historical forecast probabilities are stored separately so forecasts cannot overwrite weather observations. The dashboard's **All history** graphs show the unified readings timeline. Temporary recent-reading model backfill values are excluded from ordinary history graphs and do not feed server-side alert baselines.

### Temporary recent-reading fallback for dashboard meters

On installation, GaugeIQ makes a best-effort request for the most recent 24 hours of hourly Open-Meteo model values. The scheduled monitor refreshes this separate `Open-Meteo Recent Backfill` dataset about once an hour (using the existing 30-minute cron; only refresh when the previous successful backfill is at least 45 minutes old). On existing installations, the first scheduled run creates it automatically if no recent-backfill success has been recorded.

Weather Volatility Index (WVI) and Conditions Trend first calculate from live monitor readings exactly as before. Only when a live-only calculation cannot produce a result may that meter temporarily retry with recent backfill values in the same three-hour window. Model values retain their actual hourly timestamps, duplicate times prefer live readings, and a visible note identifies when fallback estimates were used. As soon as the live-only calculation can produce a result again, the meter stops using the fallback. These estimates are kept out of ordinary history graphs and do not feed server-side alert baselines. Installation and cron treat this backfill as best-effort, so a provider failure does not interrupt normal live monitoring.

## Independent monitoring locations

GaugeIQ supports a second monitored place without replacing the primary location.

1. Sign in to Admin and open **Location & historical data**.
2. Enter a name and coordinates for **Second monitoring location**, or use **Use device location**.
3. Save the second location. This enables its scheduled monitoring; Location 1 remains unchanged.
4. Use the location selector near the top of the dashboard to switch between the two places. The Alerts page also has a location selector.

Each location has its own current readings, historical weather imports, recent-reading backfill, forecast data, alert rules, comparison window, alert status and monitoring health. The hourly server monitor checks each enabled location independently. A failure at one place does not prevent the other place from being checked.

Push subscriptions remain shared across the GaugeIQ installation, but notification messages identify the location that triggered the alert. The detailed forecast, history graphs, dashboard map centre and manually selected rectangular map coverage area follow the selected location. The map coverage rectangle can be configured separately for each location in Weather Map Appearance; colour palettes and other visual styling remain shared on the device. ECMWF historical map-frame scheduling remains shared.

GaugeIQ detects when saved coordinates change. It keeps the old records in the database, but excludes them from the current location's readings and history, and resets the affected location's recent backfill. Each location's timezone is detected from Open-Meteo and used for its forecasts, history and scheduled alerts.

Opening the dashboard does not trigger a server-side weather refresh. Both locations are updated by the existing hourly cPanel monitoring job.

## Weather monitoring and dashboard insights

GaugeIQ records:

- Atmospheric pressure
- Relative humidity
- Wind speed
- Wind direction

Alerts can be configured independently. Wind monitoring supports speed thresholds, direction-change thresholds, and specific compass directions. Direction calculations use degrees and correctly handle the 0°/360° boundary.

### Weather Volatility Index (WVI) score

The dashboard's **Weather Volatility Index (WVI)** is the weighted weather-change calculation across the latest three-hour observation window: 10 means high volatility, and 0 means little detected volatility. It is an indicator of recent change, not a forecast or probability of rain. Push alerts use the same weighted score and alert when the WVI rises to or above the configured threshold. The score is based on cumulative movement across three hours. The card lists only the signals whose movement exceeds their configured trigger, showing the excess above normal directly.

For each available signal, GaugeIQ calculates a severity from 0 to 1, applies its configured weight, and normalizes over signals with valid readings:

`changeScore = 10 × weighted severity sum ÷ valid-signal weight sum`

`wviScore = changeScore`

The WVI is rounded to one decimal place and limited to the 0–10 range. Missing readings are excluded rather than treated as zero. Signal weights and trigger/full-severity thresholds remain configurable through the existing weather-formula settings. These engineering thresholds have not yet been statistically calibrated, so WVI should be interpreted as an indicator of recent change rather than a calibrated risk prediction.

The contributing-signal list is visible directly in the card. It omits signals at or below their configured trigger and displays only the positive excess, without exposing the raw cumulative movement or trigger values.

## Observed satellite cloud, precipitation and lightning feeds

GaugeIQ acquires cloud and lightning NetCDF products directly from EUMETSAT using the authenticated standalone EUMDAC client. Rainfall remains on the historical satellite-image-tile method. The three feeds are independently acquired, validated, published and monitored; a failure in one must not block the others or remove last-good map data.

- **MTG-FCI cloud mask:** `cron/refresh-cloud-native-local.sh` searches EUMETSAT collection `EO:EUM:DAT:0678`, selects four hourly products where available (30-minute fallback), reuses validated local products and downloads only missing products. The native geostationary decoder converts the 5568×5568 enum/quality grid into 1024px Web Mercator mask tiles. The PHP adapter converts the byte mask to PNG for the existing cloud/Natural Colour recolouring pipeline. Natural Colour RGB background tiles are matched within ten minutes.
- **Rainfall imagery:** the existing cPanel prefetcher retrieves EUMETSAT WMS rainfall image tiles from `msg_fes:h60b`, applies the historical PNG recolouring, and matches rainfall observations independently within one hour of cloud frames. This is the WMS satellite-image layer only; GaugeIQ does not use H60B NetCDF, H-SAF FTP, a home rain server or a GitHub data relay.
- **MTG-LI lightning:** `cron/refresh-lightning-native-local.sh` searches collection `EO:EUM:DAT:0691` using the official EUMDAC 4 standalone Linux client, safely extracts product archives through PHP ZipArchive, runs the packaged native lightning decoder and atomically publishes validated JSON.
- The existing `cron/prefetch-eumetsat-observations.php` starts cloud and lightning workers concurrently. Each worker has its own lock, status file and isolated EUMDAC client state directory; atomic publication preserves the last known-good product catalogue/payload on failure. No additional cPanel cron entries are required.
- The cPanel-compatible cloud decoder is built against the AlmaLinux 8 / glibc 2.28 baseline by `.github/workflows/mtg-cloud-native-cpanel-build.yml`. The package includes its NetCDF-C/PROJ shared libraries and `proj-data/proj.db`. GitHub Actions is used only for CI, native runtime builds and release packaging—not live weather acquisition or data relays.
- The admin health panel reports cloud, rainfall and lightning freshness separately and shows cloud/lightning worker status independently.

Private EUMDAC credentials are stored in `config/observed-feeds.env` as `EUMDAC_USER` and `EUMDAC_PW`. See [the cPanel-native observed-feed migration guide](docs/CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md) for architecture, runtime requirements, validation and cutover gates.

## Project status

Foundation, Web Push delivery, SQLite/MySQL database support, first-run installation, humidity monitoring, wind speed monitoring, wind direction monitoring, configurable alert rules, cooldowns, alert-event storage, and the initial mobile alert settings screen are implemented. The dashboard includes a unified historical-plus-live timeline, recent alert history, light/dark/follow-device appearance controls, scheduled monitoring health information. Production releases are packaged with Composer dependencies bundled.

## Admin system logs

Administrators can open **Administration → Configuration → System logs** to inspect files stored directly in `storage/logs/`. The viewer is read-only, requires an authenticated admin session, lists only regular files in that directory (not subdirectories or symlinks), and displays a bounded tail of the selected file to avoid loading unbounded log data into the browser.
