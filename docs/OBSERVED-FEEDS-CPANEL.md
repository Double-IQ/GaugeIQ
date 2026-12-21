# GaugeIQ observed-feed migration: cPanel runtime check

The H60B precipitation and MTG-LI lightning feeds are being moved to independent cPanel acquisition, decoding, local storage and API-serving jobs. GitHub Actions must not be part of either feed's runtime path.

Before enabling either new pipeline, verify the actual cPanel host. This check is deliberately read-only with respect to GaugeIQ production data. It checks H60B/PHP host capabilities only and does not rerun the separately prepared MTG-LI native decoder smoke test.

## Run the one-time diagnostic from cPanel

In **cPanel → Cron Jobs**, temporarily add this command:

\`\`\`sh
/bin/bash /home/bicheveb/GaugeIQ/tools/observed-feeds/check-cpanel-runtime.sh >> /home/bicheveb/gaugeiq-observed-feed-runtime.log 2>&1
\`\`\`

Set it to run every minute temporarily. After it has run once, remove that temporary cron entry. Do not change the existing pressure, satellite-prefetch, release-update, or any other cron entries.

Open the log file from cPanel File Manager:

\`\`\`
/home/bicheveb/gaugeiq-observed-feed-runtime.log
\`\`\`

The script reports:
- Host architecture and glibc version.
- Python interpreter and availability of \`numpy\`, \`netCDF4\`, \`pyproj\`, \`eumdac\`, and \`pip\`.
- PHP CLI version, relevant PHP extensions and disabled process functions.
- GaugeIQ storage write access and available disk space.
- Whether feed credential variable names are present in the cron environment. Credential values are never printed or read into the report.

It does not contact H-SAF or EUMETSAT, download source files, decode observations, touch live caches, or change an API response. The native decoder smoke test uses an isolated temporary directory and removes it when finished.

## Why this check is required

The repository already contains a bundled x86_64/glibc 2.28 MTG-LI decoder, but that binary only decodes downloaded BODY NetCDF files. It does not acquire EUMETSAT products. The current publisher still uses EUMDAC under GitHub Actions, and the live PHP endpoint still falls back to the GitHub \`lightning-data\` branch.

The H60B pipeline currently downloads registered H-SAF FTP products and uses Python \`numpy\`, \`netCDF4\` and \`pyproj\` to export geolocated native grids. The live prefetch job currently obtains those grids from the GitHub \`h60b-data\` branch.

The runtime report tells us whether cPanel can run the existing H60B Python toolchain and provides the PHP, storage and credential-environment facts needed to design the local acquisition job. The MTG-LI native decoder has its own separate validation path; this diagnostic deliberately does not run or repeat that lightning test.

## Migration safety rules

- Do not switch production APIs to local-only data until both local acquisition and decoding jobs have produced validated real observations on cPanel.
- Keep H60B and MTG-LI refresh jobs independent of each other and of satellite cloud-image prefetching.
- Store original NetCDF inputs, decoded outputs, logs and credentials outside the public document root.
- Use atomic file replacement and retain the last known-good local observation if an acquisition or decode fails.
- Keep the existing live API fallback paths until local feed freshness, payload schema and decoder parity have been verified on the host.
- After cutover, remove GitHub data-branch reads and scheduled publishing workflows; retain GitHub only for source control, release distribution and non-runtime CI tests.
- Never put H-SAF or EUMETSAT credentials in chat, source control, public files, or diagnostic output.
