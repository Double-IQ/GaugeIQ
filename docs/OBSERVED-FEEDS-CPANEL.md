# Observed-feed cPanel migration

This page is retained as a short entry point for the cPanel runtime diagnostic. The current implementation and complete migration procedure are maintained in [CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md](CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md).

## Read-only host diagnostic

The diagnostic is included at `tools/observed-feeds/check-cpanel-runtime.sh`. It checks cPanel host capabilities only; it does not download products, decode observations, modify caches, change production APIs, or invoke live decoders.

Run it from cPanel Cron Jobs with:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/gaugeiq-observed-feed-runtime.log 2>&1
```

Temporarily schedule it once, inspect the log in File Manager, and then remove the temporary diagnostic entry. Do not change existing production cron jobs.

The diagnostic reports x86_64/glibc compatibility, the native H60B and MTG-LI decoders, the official EUMDAC standalone client, shared-library resolution, curl/netrc support, PHP ZipArchive and zlib, storage write access, disk space, and whether the required credential variable names are present in the private environment file or current process environment. It never prints credential values. No host Python installation is required.

## Current implementation status

- Python-free native cPanel entrypoints are implemented: `cron/refresh-h60b-native-local.sh` and `cron/refresh-lightning-native-local.sh`.
- Both local-only consumer switches exist and remain disabled by default. The official EUMDAC 4 standalone client is packaged separately from the already-validated native lightning decoder.
- Existing GitHub-backed fallbacks and publishing workflows remain active until actual cPanel acquisition, decoder parity, freshness, and stability have been proven.
- The implementation is prepared on a review branch: both native workers are coordinated by the existing satellite prefetch cron, with no additional cPanel cron entry. Production remains unchanged until the reviewed branch is merged and deployed.

See the canonical migration guide for the current worker paths, credential setup, tests, staging procedure, acceptance criteria, and cutover sequence.
