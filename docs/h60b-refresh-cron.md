# H60B native observation refresh

GaugeIQ's H60B publisher writes a new native NetCDF-derived grid every 15 minutes. The dashboard stores a location-specific Rain Radar snapshot in SQLite, so the snapshot must be refreshed independently of the general pressure-monitor schedule.

Add this as a separate cPanel Cron Job:

- **Schedule:** every 15 minutes (`*/15 * * * *`)
- **Command:**

```sh
/opt/cpanel/ea-php84/root/usr/bin/php -q /home/bicheveb/GaugeIQ/cron/check-h60b.php >> /home/bicheveb/h60b-refresh.log 2>&1
```

The job downloads the latest published native H60B grid only when the local copy is older than 15 minutes, updates location snapshots in SQLite, handles the optional second location, and prevents overlapping refreshes with a file lock.

It does not fetch ECMWF, satellite image tiles, or lightning data. The general check-pressure.php monitor remains unchanged. SpectraIQ verification is on-demand and is not part of this cron.
