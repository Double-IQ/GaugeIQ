# Observed-feed cPanel migration

This page is retained as a short entry point for the cPanel runtime diagnostic. The current implementation and complete migration procedure are maintained in [CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md](CPANEL-NATIVE-OBSERVED-FEED-MIGRATION.md).

## Read-only host diagnostic

The diagnostic is included at `tools/observed-feeds/check-cpanel-runtime.sh`. It checks cPanel host capabilities only; it does not download products, decode observations, modify caches, change production APIs, or invoke the native lightning decoder.

Run it from cPanel Cron Jobs with:

```sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/gaugeiq-observed-feed-runtime.log 2>&1
```

Temporarily schedule it once, inspect the log in File Manager, and then remove the temporary diagnostic entry. Do not change existing production cron jobs.

The diagnostic reports architecture/glibc, the selected Python interpreter and its relevant modules, EUMDAC CLI discovery, PHP CLI/extensions, storage write access, disk space, and whether the required credential variable names are present in the private environment file or current process environment. It never prints credential values.

## Current implementation status

- Independent cPanel H60B and MTG-LI worker entrypoints are implemented.
- Both local-only consumer switches exist and remain disabled by default.
- Existing GitHub-backed fallbacks and publishing workflows remain active until actual cPanel acquisition, decoder parity, freshness, and stability have been proven.
- No new production cron entries or cutover changes have been made.

See the canonical migration guide for the current worker paths, credential setup, tests, staging procedure, acceptance criteria, and cutover sequence.
