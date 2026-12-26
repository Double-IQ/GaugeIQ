# Observed satellite feeds — cPanel

The target architecture and migration checklist are maintained in [CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md](CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md).

## Target feed layout

- Cloud: direct authenticated EUMDAC acquisition of MTG-FCI CLM NetCDF (`EO:EUM:DAT:0678`).
- Rain: locally prepared EUMETSAT satellite image tiles using the historical WMS rainfall layer. No H60B NetCDF, FTP or home-server relay.
- Lightning: direct authenticated EUMDAC acquisition of MTG-LI NetCDF (`EO:EUM:DAT:0691`).

Each feed must be independently acquired, validated, published and monitored. Failed refreshes preserve the last good published data. GitHub Actions is limited to CI, native runtime builds and release packaging; it is not a live data source or relay.

## cPanel diagnostic status

`tools/observed-feeds/check-cpanel-runtime.sh` now checks the direct EUMDAC standalone client, native MTG-LI decoder, PHP ZipArchive and cPanel storage/runtime requirements. It no longer checks H60B native binaries, H-SAF FTP or home-server credentials. The cloud NetCDF worker is not yet packaged, so this diagnostic is not the final migration acceptance check.

Do not add or change production cron entries during this migration. Preserve the existing satellite prefetch cadence and use the existing cPanel Cron UI only after the final worker wiring and release package have been reviewed.

## Current implementation status

- Lightning API local-only cutover and removal of the GitHub runtime fallback are in the draft migration PR. Actual cPanel acquisition and deployed map verification remain outstanding.
- Independent cloud/rain freshness reporting is being updated.
- MTG-FCI cloud NetCDF acquisition/decoder is not yet implemented.
- Historical WMS rain palette rendering, one-hour cloud/rain timestamp matching, 1024px tile prefetch/recolour and WMS provenance publication are implemented in the draft branch; full regression and real-tile verification remain outstanding.
- Obsolete H60B NetCDF/home-server APIs, native decoder assets, tests and build workflow are being removed after dependency checks. The WMS layer identifier `msg_fes:h60b` remains because it is the historic rainfall imagery layer, not because GaugeIQ uses H60B NetCDF.

The migration is incomplete. Keep the draft PR unmerged until the acceptance gates in the canonical migration guide are met and the user approves the merge/deployment.
