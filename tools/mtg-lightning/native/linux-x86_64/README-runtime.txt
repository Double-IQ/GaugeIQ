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

cPanel deployment
-----------------
1. In cPanel > Git Version Control, open the existing GaugeIQ repository at /home/bicheveb/GaugeIQ.
2. Use Update from Remote for the main branch. This brings the committed native/linux-x86_64 runtime into the server checkout.
3. Do not change any existing cron jobs or the live lightning publisher for this installation check.
4. Run the safe runtime-only smoke test from cPanel's cron interface as a one-time command:
     /bin/bash /home/bicheveb/GaugeIQ/tools/mtg-lightning/native/linux-x86_64/verify-runtime.sh
   Check its output in the cron log. It must end with:
     PASS: native MTG-LI decoder runs on this cPanel host.
   The script uses a temporary empty input folder and removes it afterwards. It does not read or write production lightning data.
5. After the smoke test passes, a real BODY NetCDF file is still required for the live-host parity test. The native decoder does not acquire EUMETSAT data. Keep this separate from the existing publisher until that real-file test passes.

The smoke test is deliberately invoked with /bin/bash because Git checkouts do not preserve executable mode through every cPanel deployment method.
