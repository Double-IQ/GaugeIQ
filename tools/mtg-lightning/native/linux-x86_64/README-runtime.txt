GaugeIQ native MTG-LI decoder
Platform: Linux x86_64, glibc 2.28 baseline (AlmaLinux 8)
Executable: bin/decode_lightning
Bundled NetCDF/HDF5 and other non-glibc runtime libraries: lib/
Run from cron or shell:
  ./bin/decode_lightning --input-dir /absolute/path/to/netcdf --output /absolute/path/to/latest.json
Optional deterministic test clock:
  --now-utc 2026-12-18T12:05:00Z
The host must provide glibc 2.28 or newer. Do not invoke through PHP exec/shell_exec.
This artifact is a decoder only; it does not acquire EUMETSAT data or publish the live feed.
