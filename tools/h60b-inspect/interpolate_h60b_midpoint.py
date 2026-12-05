#!/usr/bin/env python3
"""Create a true temporal midpoint from two H-SAF H60B observations.

Rainfall is decoded to mm/h before interpolation. Missing pixels stay missing
unless both endpoint observations contain a valid measurement. The output is
a georeferenced Float32 GeoTIFF; it is not a blend of rendered WMS colours.
"""
from __future__ import annotations

import argparse
import gzip
import tempfile
from pathlib import Path

import numpy as np
import rasterio
from netCDF4 import Dataset
from rasterio.crs import CRS
from rasterio.transform import from_origin


def open_source(path: Path):
    if path.name.lower().endswith(".gz"):
        handle = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(handle.name)
        handle.close()
        with gzip.open(path, "rb") as source, temp_path.open("wb") as target:
            target.write(source.read())
        return Dataset(str(temp_path), "r"), temp_path
    return Dataset(str(path), "r"), None


def decode(ds: Dataset) -> tuple[np.ndarray, dict]:
    if "rr" not in ds.variables or "nx" not in ds.variables or "ny" not in ds.variables:
        raise ValueError("H60B input must contain rr, nx and ny")
    var = ds.variables["rr"]
    var.set_auto_maskandscale(False)
    raw = np.asarray(var[:], dtype=np.float32)
    invalid = ~np.isfinite(raw)
    for key in ("_FillValue", "missing_value"):
        marker = getattr(var, key, None)
        if marker is not None:
            for value in np.asarray(marker).reshape(-1):
                invalid |= raw == float(value)
    values = raw * float(getattr(var, "scale_factor", 1.0)) + float(getattr(var, "add_offset", 0.0))
    values[invalid] = np.nan

    height = float(getattr(ds, "satellite_altitude", 35785831.0))
    x = np.asarray(ds.variables["nx"][:], dtype=np.float64) * height
    y = np.asarray(ds.variables["ny"][:], dtype=np.float64) * height
    projection = str(getattr(ds, "gdal_projection", ""))
    if "+proj=geos" not in projection:
        raise ValueError("H60B input is missing its geostationary projection")
    if values.shape != (len(y), len(x)):
        raise ValueError("H60B rainfall dimensions do not match nx/ny coordinates")
    if len(x) < 2 or len(y) < 2:
        raise ValueError("H60B scan grid is too small")
    dx, dy = float(np.median(np.diff(x))), float(np.median(np.diff(y)))
    if not np.allclose(np.diff(x), dx, rtol=1e-5, atol=2.0):
        raise ValueError("H60B x scan coordinates are not regularly spaced")
    if not np.allclose(np.diff(y), dy, rtol=1e-5, atol=2.0):
        raise ValueError("H60B y scan coordinates are not regularly spaced")

    # Normalize to north-up, east-right raster orientation.
    if dx < 0:
        values, x, dx = values[:, ::-1], x[::-1], -dx
    if dy > 0:
        values, y, dy = values[::-1, :], y[::-1], -dy
    transform = from_origin(float(x[0] - dx / 2), float(y[0] + abs(dy) / 2), dx, abs(dy))
    return values, {
        "crs": CRS.from_string(projection), "transform": transform,
        "width": len(x), "height": len(y), "units": str(getattr(var, "units", "mm/h")),
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("earlier", type=Path)
    parser.add_argument("later", type=Path)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--fraction", type=float, default=0.5,
                        help="Temporal position between endpoints (default: 0.5)")
    args = parser.parse_args()
    if not 0.0 < args.fraction < 1.0:
        parser.error("--fraction must be strictly between 0 and 1")

    first_ds = second_ds = None
    first_tmp = second_tmp = None
    try:
        first_ds, first_tmp = open_source(args.earlier)
        second_ds, second_tmp = open_source(args.later)
        first, first_meta = decode(first_ds)
        second, second_meta = decode(second_ds)
        if first.shape != second.shape:
            raise ValueError("Endpoint H60B grids have different dimensions")
        if first_meta["crs"] != second_meta["crs"] or first_meta["transform"] != second_meta["transform"]:
            raise ValueError("Endpoint H60B grids are not spatially aligned")

        valid = np.isfinite(first) & np.isfinite(second)
        midpoint = np.full(first.shape, -9999.0, dtype=np.float32)
        midpoint[valid] = (
            first[valid] * (1.0 - args.fraction) + second[valid] * args.fraction
        ).astype(np.float32)
        args.out.parent.mkdir(parents=True, exist_ok=True)
        profile = {
            "driver": "GTiff", "height": first_meta["height"], "width": first_meta["width"],
            "count": 1, "dtype": "float32", "crs": first_meta["crs"],
            "transform": first_meta["transform"], "nodata": -9999.0,
            "compress": "deflate", "predictor": 3, "tiled": True,
            "blockxsize": 256, "blockysize": 256,
        }
        with rasterio.open(args.out, "w", **profile) as dst:
            dst.write(midpoint, 1)
            dst.set_band_description(1, "Interpolated instantaneous rainfall rate")
            dst.update_tags(
                units="mm/h", source="H-SAF H60B",
                frame_type="synthetic_temporal_midpoint",
                interpolation_fraction=str(args.fraction),
                earlier_source=args.earlier.name, later_source=args.later.name,
            )
        print(
            f"Created {args.out}: {int(valid.sum()):,} valid midpoint pixels; "
            f"{int((~valid).sum()):,} pixels remain nodata; "
            f"fraction={args.fraction:.3f}"
        )
    finally:
        if first_ds is not None:
            first_ds.close()
        if second_ds is not None:
            second_ds.close()
        if first_tmp is not None:
            first_tmp.unlink(missing_ok=True)
        if second_tmp is not None:
            second_tmp.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
