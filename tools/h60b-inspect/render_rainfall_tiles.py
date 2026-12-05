#!/usr/bin/env python3
"""Render an interpolated H60B mm/h GeoTIFF into GaugeIQ's transparent XYZ PNG tiles."""
from __future__ import annotations

import argparse
from pathlib import Path

import numpy as np
import rasterio
from rasterio.enums import Resampling
from rasterio.transform import from_bounds
from rasterio.warp import reproject
from PIL import Image

WEB_MERCATOR_HALF_WORLD = 20037508.342789244


def tile_bounds(z: int, x: int, y: int) -> tuple[float, float, float, float]:
    span = (2.0 * WEB_MERCATOR_HALF_WORLD) / (1 << z)
    left = -WEB_MERCATOR_HALF_WORLD + x * span
    right = left + span
    top = WEB_MERCATOR_HALF_WORLD - y * span
    bottom = top - span
    return left, bottom, right, top


def colourise(values: np.ndarray, nodata: float) -> np.ndarray:
    valid = np.isfinite(values)
    if np.isfinite(nodata):
        valid &= values != nodata
    valid &= values >= 0.2
    rgba = np.zeros((*values.shape, 4), dtype=np.uint8)
    bins = [
        (values <= 1.0, (0, 229, 255)),
        ((values > 1.0) & (values <= 2.0), (166, 255, 0)),
        ((values > 2.0) & (values <= 5.0), (255, 140, 0)),
        ((values > 5.0) & (values <= 10.0), (255, 208, 0)),
        (values > 10.0, (255, 48, 48)),
    ]
    for condition, rgb in bins:
        mask = valid & condition
        rgba[mask, :3] = rgb
        rgba[mask, 3] = 255
    return rgba


def render(source: Path, output: Path, bounds: tuple[float, float, float, float],
           min_zoom: int, max_zoom: int) -> int:
    west, south, east, north = bounds
    if not (-180 <= west < east <= 180 and -85.05112878 <= south < north <= 85.05112878):
        raise ValueError("Bounds must be a valid Web Mercator longitude/latitude rectangle")
    output.mkdir(parents=True, exist_ok=True)
    written = 0
    with rasterio.open(source) as src:
        if src.crs is None:
            raise ValueError("Interpolated H60B GeoTIFF has no CRS")
        if src.count != 1:
            raise ValueError("Interpolated H60B GeoTIFF must have one rainfall band")
        for z in range(min_zoom, max_zoom + 1):
            count = 1 << z
            x_min = max(0, min(count - 1, int(np.floor((west + 180.0) / 360.0 * count))))
            x_max = max(0, min(count - 1, int(np.floor((east + 180.0) / 360.0 * count))))
            lat_to_y = lambda lat: (1.0 - np.arcsinh(np.tan(np.radians(
                np.clip(lat, -85.05112878, 85.05112878)))) / np.pi) / 2.0 * count
            y_min = max(0, min(count - 1, int(np.floor(lat_to_y(north)))))
            y_max = max(0, min(count - 1, int(np.floor(lat_to_y(south)))))
            for x in range(x_min, x_max + 1):
                for y in range(y_min, y_max + 1):
                    left, bottom, right, top = tile_bounds(z, x, y)
                    transform = from_bounds(left, bottom, right, top, 256, 256)
                    values = np.full((256, 256), -9999.0, dtype=np.float32)
                    reproject(
                        source=rasterio.band(src, 1), destination=values,
                        src_transform=src.transform, src_crs=src.crs,
                        src_nodata=src.nodata, dst_transform=transform,
                        dst_crs="EPSG:3857", dst_nodata=-9999.0,
                        resampling=Resampling.bilinear,
                    )
                    rgba = colourise(values, -9999.0)
                    target = output / str(z) / str(x) / f"{y}.png"
                    target.parent.mkdir(parents=True, exist_ok=True)
                    Image.fromarray(rgba, mode="RGBA").save(target, format="PNG", optimize=True)
                    written += 1
    if written == 0:
        raise RuntimeError("No rainfall tiles were generated for the requested bounds")
    return written


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Interpolated H60B Float32 GeoTIFF")
    parser.add_argument("--out", type=Path, required=True, help="XYZ tile output directory")
    parser.add_argument("--bounds", nargs=4, type=float, required=True,
                        metavar=("WEST", "SOUTH", "EAST", "NORTH"))
    parser.add_argument("--min-zoom", type=int, default=2)
    parser.add_argument("--max-zoom", type=int, default=4)
    args = parser.parse_args()
    if args.min_zoom < 0 or args.max_zoom < args.min_zoom or args.max_zoom > 4:
        parser.error("Zoom range must be between 0 and 4")
    count = render(args.source, args.out, tuple(args.bounds), args.min_zoom, args.max_zoom)
    print(f"Rendered {count} GaugeIQ rainfall XYZ tiles to {args.out}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
