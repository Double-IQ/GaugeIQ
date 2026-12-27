GaugeIQ native MTG-FCI CLM cloud tile decoder
Platform: Linux x86_64, glibc 2.28 baseline (AlmaLinux 8)
Usage: bin/decode_fci_cloud product.nc tile-list.txt output-directory
Tile list: one "z x y" triplet per line.
Output: 1024x1024 one-byte mask tiles at output-directory/z/x/y.bin.
Values: 0 invalid/unprocessed, 1 cloud-free, 2 cloudy (processed quality states 1-3).
NetCDF-C and PROJ shared libraries are bundled in lib/.
Set PROJ_LIB to the adjacent proj-data directory.
