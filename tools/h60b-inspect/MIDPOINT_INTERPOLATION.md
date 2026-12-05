# True EUMETSAT midpoint interpolation

These workers create a synthetic temporal midpoint from two already acquired,
timestamp-matched EUMETSAT endpoints. They do not download additional satellite
observations and must never be labelled as genuine observations.

## Rainfall

`interpolate_h60b_midpoint.py` reads the H-SAF H60B NetCDF `rr` variable,
applies its scale factor and missing-data mask, and interpolates the numerical
rainfall rate in mm/h. It requires both endpoints to share the exact scan grid
and geostationary projection. A pixel missing from either endpoint remains
NoData; it is never inferred from a rendered WMS colour. The output is a
georeferenced Float32 GeoTIFF, ready to be warped to GaugeIQ's Web Mercator
tiles and passed through the normal rainfall colour scale.

## Clouds

`interpolate_cloud_midpoint.py` uses bidirectional Farneback optical flow on
the two co-registered cloud overlay tiles. It warps both endpoints toward the
requested temporal fraction and combines them in premultiplied-alpha space.
This moves cloud structures instead of simply cross-fading stationary images.
Run it on tiles with a surrounding overlap where possible; tile-edge motion
should be checked before publishing a complete regional frame.

## Runtime

Install `numpy`, `netCDF4`, `rasterio`, and `opencv-python-headless`.
The production prefetch must only publish a midpoint after every required
rainfall and cloud tile has been generated and verified. The existing genuine
frame markers must remain untouched until the complete synthetic sequence is
ready. These scripts are processing primitives; the production FTP acquisition,
tile publication, and public API wiring are separate integration steps.
