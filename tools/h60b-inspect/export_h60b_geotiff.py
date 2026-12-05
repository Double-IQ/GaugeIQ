#!/usr/bin/env python3
"""Export H-SAF H60B rainfall and quality arrays as georeferenced GeoTIFFs."""
from __future__ import annotations
import argparse
import gzip
from pathlib import Path
import tempfile

import numpy as np
import rasterio
from netCDF4 import Dataset
from rasterio.transform import from_origin


def read_grid(var):
    var.set_auto_maskandscale(False)
    raw = np.asarray(var[:], dtype=np.float32)
    invalid = ~np.isfinite(raw)
    for key in ("_FillValue", "missing_value"):
        marker = getattr(var, key, None)
        if marker is not None:
            for value in np.asarray(marker).reshape(-1):
                invalid |= raw == float(value)
    grid = raw * float(getattr(var, "scale_factor", 1.0)) + float(getattr(var, "add_offset", 0.0))
    grid[invalid] = np.nan
    return grid


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path)
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test/decoded"))
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)

    temp_path = None
    source = args.file
    if source.name.lower().endswith(".gz"):
        temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(temp.name)
        temp.close()
        with gzip.open(source, "rb") as inp, temp_path.open("wb") as out:
            out.write(inp.read())
        source = temp_path

    try:
        with Dataset(str(source)) as ds:
            if "rr" not in ds.variables or "nx" not in ds.variables or "ny" not in ds.variables:
                raise ValueError("Expected rr, nx and ny variables")
            height = float(getattr(ds, "satellite_altitude", 35785831.0))
            x = np.asarray(ds.variables["nx"][:], dtype=np.float64) * height
            y = np.asarray(ds.variables["ny"][:], dtype=np.float64) * height
            if len(x) != ds.variables["rr"].shape[1] or len(y) != ds.variables["rr"].shape[0]:
                raise ValueError("Scan coordinate lengths do not match rainfall grid")
            dx = float(np.median(np.diff(x)))
            dy = float(np.median(np.diff(y)))
            if not np.allclose(np.diff(x), dx, rtol=1e-5, atol=2.0):
                raise ValueError("nx coordinates are not regularly spaced")
            if not np.allclose(np.diff(y), dy, rtol=1e-5, atol=2.0):
                raise ValueError("ny coordinates are not regularly spaced")
            projection = str(getattr(ds, "gdal_projection", ""))
            if "+proj=geos" not in projection:
                raise ValueError("Missing geostationary projection metadata")

            grids = [("rr", "rainfall", "mm/h", "Instantaneous rain rate")]
            if "qind" in ds.variables:
                grids.append(("qind", "quality", "percent", "Pixel quality index"))
            summary = []
            for variable, suffix, units, description in grids:
                grid = read_grid(ds.variables[variable])
                x_axis, y_axis = x.copy(), y.copy()
                x_step, y_step = dx, dy
                if x_step < 0:
                    grid = grid[:, ::-1]
                    x_axis = x_axis[::-1]
                    x_step = -x_step
                if y_step > 0:
                    grid = grid[::-1, :]
                    y_axis = y_axis[::-1]
                    y_step = -y_step
                nodata = -9999.0
                grid = grid.astype(np.float32)
                grid[~np.isfinite(grid)] = nodata
                output = args.out / ("h60b_" + suffix + ".tif")
                transform = from_origin(float(x_axis[0] - x_step / 2),
                                         float(y_axis[0] + abs(y_step) / 2),
                                         x_step, abs(y_step))
                with rasterio.open(
                    output, "w", driver="GTiff", height=grid.shape[0], width=grid.shape[1],
                    count=1, dtype="float32", crs=rasterio.crs.CRS.from_string(projection),
                    transform=transform, nodata=nodata, compress="deflate", predictor=3,
                    tiled=True, blockxsize=256, blockysize=256,
                ) as dst:
                    dst.write(grid, 1)
                    dst.set_band_description(1, description)
                    dst.update_tags(1, units=units, source="H-SAF H60B")
                with rasterio.open(output) as check:
                    if check.width != grid.shape[1] or check.height != grid.shape[0] or check.crs is None:
                        raise RuntimeError("GeoTIFF verification failed for " + str(output))
                    probe_row, probe_col = 2950, 2654
                    if grid.shape[0] > probe_row and grid.shape[1] > probe_col:
                        stored_probe = float(check.read(1)[probe_row, probe_col])
                        expected_probe = float(grid[probe_row, probe_col])
                        if not np.isclose(stored_probe, expected_probe, rtol=1e-6, atol=1e-6):
                            raise RuntimeError(
                                f"GeoTIFF pixel verification failed for {variable}: "
                                f"stored={stored_probe}, expected={expected_probe}"
                            )
                    summary.append({
                        "file": str(output), "shape": [check.height, check.width],
                        "crs": check.crs.to_string(), "bounds": list(check.bounds),
                        "pixel_size": list(check.res), "nodata": check.nodata, "units": units,
                    })
            print("Verified H60B GeoTIFF outputs:")
            for item in summary:
                print(item)
    finally:
        if temp_path:
            temp_path.unlink(missing_ok=True)


if __name__ == "__main__":
    main()
