GaugeIQ native H-SAF H60B decoder
Platform: Linux x86_64, glibc 2.28 baseline (AlmaLinux 8)
Usage: bin/decode_h60b input.nc.gz /absolute/output/directory [threshold-mm-h]
NetCDF, PROJ and other non-glibc runtime libraries are bundled in lib/.
This binary decodes a previously acquired native H60B NetCDF file.
It does not yet acquire H-SAF FTP data.
