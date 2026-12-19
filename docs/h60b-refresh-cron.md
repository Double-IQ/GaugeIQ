# H60B native observation refresh

GaugeIQ's regular `cron/check-pressure.php` monitor already refreshes the location-specific H60B Rain Intelligence snapshot by calling `H60BRainAnalysisService::refresh()` for each enabled location.

That service downloads the latest published native H60B NetCDF-derived grid when the local copy is older than 10 minutes, then updates the SQLite snapshots. It also retains the existing EUMETSAT precipitation-tile analysis as a visual-only fallback when native data is unavailable.

**No separate cPanel H60B cron is required.** Do not add a `check-h60b.php` schedule. The H60B publisher workflow remains responsible for producing and publishing the latest native grid; the existing cPanel monitor consumes it during its normal run.

The EUMETSAT satellite-image preparation schedule remains separate because it prepares map imagery. That does not require a second cPanel job to refresh the H60B Rain Intelligence snapshot.
