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
The final RGBA tile is saved as an optimised, lossless PNG so transparency and
cloud-edge detail are preserved while reducing phone transfer size. The map
renders this tile as-is; it does not apply a second cloud colour treatment.
Run it on tiles with a surrounding overlap where possible; tile-edge motion
should be checked before publishing a complete regional frame.

## Runtime

Install `numpy`, `netCDF4`, `rasterio`, and `opencv-python-headless`.
The production prefetch must only publish a midpoint after every required
rainfall and cloud tile has been generated and verified. The existing genuine
frame markers must remain untouched until the complete synthetic sequence is
ready. These scripts are processing primitives; the production FTP acquisition,
tile publication, and public API wiring are separate integration steps.


## Four-observation sequence builder

The `build_midpoint_sequence.py` utility accepts the four already-downloaded H60B endpoint files, their four exact UTC timestamps, and four matching cloud-tile folders. It creates exactly three 50:50 midpoint frames (one between each adjacent pair). The cloud endpoint folders must contain identical XYZ tile paths. The builder writes a manifest containing each synthetic timestamp and both source timestamps, and only renames its staging directory into place after all three rainfall rasters and all cloud tiles have succeeded. It refuses to overwrite an existing output directory. No observation downloads are made by this builder.

Cloud tiles are currently processed individually. The production publisher must validate tile-edge continuity and the complete region footprint before making the sequence available to clients.


## Rainfall tile rendering

`render_rainfall_tiles.py` reprojects each interpolated H60B GeoTIFF into the configured Web Mercator XYZ tile footprint at z2–z4. It colours the numerical mm/h values using GaugeIQ's existing five-step rain palette exactly once and makes values below 0.2 mm/h and NoData transparent. Rainfall midpoint tiles are saved as optimised PNGs; the map displays the finished colours without a second palette pass. The sequence builder requires the current region rectangle as input and records both the source raster and rendered tile directory in the manifest. This keeps numeric interpolation ahead of all display styling.
