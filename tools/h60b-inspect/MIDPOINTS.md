## Midpoint frame generation

`generate_midpoint.py` creates one genuine temporal midpoint tile from two
timestamp-matched endpoints:

- Rainfall: reads the decoded H-SAF H60B `rr` grids (mm/h), reprojects both
  numeric grids to the requested Web Mercator XYZ tile, averages the values
  per pixel, then applies GaugeIQ's rainfall palette. Values below 0.2 mm/h
  remain transparent.
- Clouds: uses bidirectional Farneback optical flow to warp each endpoint
  cloud tile toward the halfway time, then composites the warped fields with
  alpha-aware blending. This is motion-compensated interpolation, not a
  simple crossfade.

Example (one tile):

```bash
python tools/h60b-inspect/generate_midpoint.py \
  --rain-first storage/h60b/first.nc.gz \
  --rain-second storage/h60b/second.nc.gz \
  --cloud-first storage/eumetsat/cloud-first.png \
  --cloud-second storage/eumetsat/cloud-second.png \
  --z 4 --x 8 --y 7 \
  --out-dir storage/eumetsat/midpoints/20261205T1030Z/4/8/7
```

Dependencies: `numpy`, `netCDF4`, `rasterio`, and `opencv-python-headless`.

The generator is intentionally a separate, testable stage. It must only be
published by the hourly EUMETSAT prefetch after both endpoint observations,
their matching cloud tiles, and all generated midpoint tiles have been
verified. The original four observed frames remain authoritative and unchanged.
