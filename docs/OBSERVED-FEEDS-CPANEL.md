# Observed satellite feeds — cPanel

The target architecture and migration checklist are maintained in [CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md](CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md).

## Target feed layout

- Cloud: direct authenticated EUMDAC acquisition of MTG-FCI CLM NetCDF (`EO:EUM:DAT:0678`).
- Rain: locally prepared EUMETSAT satellite image tiles using the historical WMS rainfall layer. No H60B NetCDF, FTP or home-server relay.
- Lightning: direct authenticated EUMDAC acquisition of MTG-LI NetCDF (`EO:EUM:DAT:0691`).

Each feed must be independently acquired, validated, published and monitored. Failed refreshes preserve the last good published data. GitHub Actions is limited to CI, native runtime builds and release packaging; it is not a live data source or relay.

## cPanel diagnostic status

`tools/observed-feeds/check-cpanel-runtime.sh` checks the direct EUMDAC standalone client, native MTG-LI and MTG-FCI decoders, bundled PROJ database, PHP ZipArchive/GD and cPanel storage/runtime requirements. It does not require H-SAF FTP or home-server credentials. The MTG-FCI AlmaLinux 8/glibc 2.28 package is vendored in the PR branch; native build, RPATH/ABI checks and synthetic decoding passed on PR head `8c5dba111ba7fb1e3666572011f449901a0f5c46`. The diagnostic script is read-only and checks the target host's architecture/glibc, packaged decoders and EUMDAC client, PHP ZipArchive/cURL/GD/proc_open, storage permissions and private credentials. Its full runtime check and live worker test must still run on the target cPanel host.

Do not add or change production cron entries during this migration. Preserve the existing satellite prefetch cadence and use the existing cPanel Cron UI only after the final worker wiring and release package have been reviewed.

## Current implementation status

- Lightning API local-only cutover and removal of the GitHub runtime fallback are implemented in the draft migration PR. Actual cPanel acquisition and deployed map verification remain outstanding.
- Cloud, rain and lightning freshness/worker status is exposed independently in the admin health panel. Cloud and lightning acquisition workers start concurrently and use isolated EUMDAC client state directories.
- MTG-FCI cloud NetCDF acquisition, four-frame catalogue publication, native geostationary decoding, PHP mask-to-PNG conversion and prefetch integration are implemented in the draft branch. The native cPanel package build/vendor workflow and all reported CI checks passed on PR head `8c5dba111ba7fb1e3666572011f449901a0f5c46`; any later code change must pass CI again.
- Historical WMS rain palette rendering, one-hour cloud/rain timestamp matching, 1024px tile prefetch/recolour and WMS provenance publication are implemented in the draft branch; automated regression tests pass, but real WMS tile palette, dimensions and transparency verification remains outstanding.
- The H60B NetCDF/home-server/FTP relay architecture has been retired from runtime paths. The WMS layer identifier `msg_fes:h60b` remains only as the historic rainfall imagery layer; it does not imply H60B NetCDF use.

The migration is incomplete. Keep the draft PR unmerged until the acceptance gates in the canonical migration guide are met and the user approves the merge/deployment.
