#!/usr/bin/env python3
"""Generate a real 50:50 EUMETSAT midpoint from two H-SAF H60B grids and cloud tiles.

Rainfall is interpolated numerically in mm/h before colourisation. Cloud pixels are
motion-compensated with bidirectional Farneback optical flow before midpoint
compositing. This tool deliberately does not treat WMS RGB colours as measurements.
"""
from __future__ import annotations

import argparse
import gzip
import tempfile
from pathlib import Path

import cv2
import numpy as np
import rasterio
from netCDF4 import Dataset
from rasterio.crs import CRS
from rasterio.transform import from_origin
from rasterio.warp import reproject, Resampling

WORLD = 20037508.342789244
TILE_SIZE = 256
NODATA = -9999.0


def open_netcdf(path: Path):
    if path.name.lower().endswith(".gz"):
        temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(temp.name)
        temp.close()
        with gzip.open(path, "rb") as src, temp_path.open("wb") as dst:
            while chunk := src.read(1024 * 1024):
                dst.write(chunk)
        return Dataset(str(temp_path)), temp_path
    return Dataset(str(path)), None


def read_rain_grid(path: Path) -> tuple[np.ndarray, rasterio.Affine, CRS]:
    ds, temp_path = open_netcdf(path)
    try:
        if not all(name in ds.variables for name in ("rr", "nx", "ny")):
            raise ValueError(f"{path}: expected rr, nx and ny variables")
        var = ds.variables["rr"]
        ds.set_auto_maskandscale(False)
        raw = np.asarray(var[:], dtype=np.float32)
        invalid = ~np.isfinite(raw)
        for key in ("_FillValue", "missing_value"):
            marker = getattr(var, key, None)
            if marker is not None:
                for value in np.asarray(marker).reshape(-1):
                    invalid |= raw == float(value)
        rain = raw * float(getattr(var, "scale_factor", 1.0)) + float(getattr(var, "add_offset", 0.0))
        rain[invalid] = NODATA
        height = float(getattr(ds, "satellite_altitude", 35785831.0))
        x = np.asarray(ds.variables["nx"][:], dtype=np.float64) * height
        y = np.asarray(ds.variables["ny"][:], dtype=np.float64) * height
        if rain.shape != (len(y), len(x)):
            raise ValueError(f"{path}: scan coordinates do not match rr grid")
        dx, dy = float(np.median(np.diff(x))), float(np.median(np.diff(y)))
        if not np.allclose(np.diff(x), dx, rtol=1e-5, atol=2.0) or not np.allclose(np.diff(y), dy, rtol=1e-5, atol=2.0):
            raise ValueError(f"{path}: irregular scan coordinates are not supported")
        if dx < 0:
            rain, x, dx = rain[:, ::-1], x[::-1], -dx
        if dy > 0:
            rain, y, dy = rain[::-1, :], y[::-1], -dy
        projection = str(getattr(ds, "gdal_projection", ""))
        if "+proj=geos" not in projection:
            raise ValueError(f"{path}: missing geostationary projection")
        transform = from_origin(float(x[0] - dx / 2), float(y[0] + abs(dy) / 2), dx, abs(dy))
        return rain.astype(np.float32), transform, CRS.from_string(projection)
    finally:
        ds.close()
        if temp_path:
            temp_path.unlink(missing_ok=True)


def tile_transform(z: int, x: int, y: int):
    span = (2.0 * WORLD) / (1 << z)
    west = -WORLD + x * span
    north = WORLD - y * span
    return from_origin(west, north, span / TILE_SIZE, span / TILE_SIZE)


def rain_midpoint_png(first: Path, second: Path, z: int, x: int, y: int, output: Path) -> dict:
    a, src_transform, src_crs = read_rain_grid(first)
    b, b_transform, b_crs = read_rain_grid(second)
    if a.shape != b.shape or src_transform != b_transform or src_crs != b_crs:
        raise ValueError("H60B endpoint grids do not share the same grid geometry")
    dst_transform = tile_transform(z, x, y)
    shape = (TILE_SIZE, TILE_SIZE)
    projected = []
    for source in (a, b):
        target = np.full(shape, NODATA, dtype=np.float32)
        reproject(
            source=source, destination=target,
            src_transform=src_transform, src_crs=src_crs, src_nodata=NODATA,
            dst_transform=dst_transform, dst_crs="EPSG:3857", dst_nodata=NODATA,
            resampling=Resampling.bilinear,
        )
        projected.append(target)
    valid = (projected[0] != NODATA) & (projected[1] != NODATA)
    midpoint = np.full(shape, NODATA, dtype=np.float32)
    midpoint[valid] = (projected[0][valid] + projected[1][valid]) * 0.5
    rgba = np.zeros((TILE_SIZE, TILE_SIZE, 4), dtype=np.uint8)
    # GaugeIQ rainfall palette; interpolate numeric values first, then colourise.
    bands = [
        (0.2, (0, 229, 255)),
        (1.0, (166, 255, 0)),
        (2.0, (255, 140, 0)),
        (5.0, (255, 208, 0)),
        (10.0, (255, 48, 48)),
    ]
    visible = valid & (midpoint >= 0.2)
    if np.any(visible):
        values = midpoint[visible]
        levels = np.array([v for v, _ in bands], dtype=np.float32)
        palette = np.array([c for _, c in bands], dtype=np.float32)
        for channel in range(3):
            rgba[..., channel][visible] = np.interp(values, levels, palette[:, channel]).round().astype(np.uint8)
        rgba[..., 3][visible] = 255
    output.parent.mkdir(parents=True, exist_ok=True)
    if not cv2.imwrite(str(output), cv2.cvtColor(rgba, cv2.COLOR_RGBA2BGRA)):
        raise RuntimeError(f"Could not write rainfall midpoint tile: {output}")
    return {
        "output": str(output), "valid_pixels": int(valid.sum()),
        "visible_rain_pixels": int(visible.sum()),
        "midpoint_min_mm_h": float(midpoint[valid].min()) if np.any(valid) else None,
        "midpoint_max_mm_h": float(midpoint[valid].max()) if np.any(valid) else None,
        "method": "per-pixel arithmetic mean of decoded H60B rr values",
    }


def read_rgba(path: Path) -> np.ndarray:
    image = cv2.imread(str(path), cv2.IMREAD_UNCHANGED)
    if image is None:
        raise ValueError(f"Could not read cloud endpoint tile: {path}")
    if image.ndim == 2:
        image = cv2.cvtColor(image, cv2.COLOR_GRAY2BGRA)
    elif image.shape[2] == 3:
        image = cv2.cvtColor(image, cv2.COLOR_BGR2BGRA)
    else:
        image = cv2.cvtColor(image, cv2.COLOR_BGRA2RGBA)
        return image
    return cv2.cvtColor(image, cv2.COLOR_BGRA2RGBA)


def cloud_midpoint_png(first: Path, second: Path, output: Path) -> dict:
    a, b = read_rgba(first), read_rgba(second)
    if a.shape != (TILE_SIZE, TILE_SIZE, 4) or b.shape != a.shape:
        raise ValueError("Cloud endpoint tiles must both be 256x256 RGBA images")
    # Estimate motion from cloud luminance, suppressing clear/transparent pixels.
    gray_a = cv2.cvtColor(a[:, :, :3], cv2.COLOR_RGB2GRAY)
    gray_b = cv2.cvtColor(b[:, :, :3], cv2.COLOR_RGB2GRAY)
    mask_a, mask_b = a[:, :, 3] > 8, b[:, :, 3] > 8
    gray_a = cv2.bitwise_and(gray_a, gray_a, mask=mask_a.astype(np.uint8) * 255)
    gray_b = cv2.bitwise_and(gray_b, gray_b, mask=mask_b.astype(np.uint8) * 255)
    forward = cv2.calcOpticalFlowFarneback(gray_a, gray_b, None, 0.5, 4, 21, 4, 7, 1.5, 0)
    backward = cv2.calcOpticalFlowFarneback(gray_b, gray_a, None, 0.5, 4, 21, 4, 7, 1.5, 0)
    yy, xx = np.mgrid[0:TILE_SIZE, 0:TILE_SIZE].astype(np.float32)
    map_a = np.stack((xx - forward[:, :, 0] * 0.5, yy - forward[:, :, 1] * 0.5), axis=-1)
    map_b = np.stack((xx - backward[:, :, 0] * 0.5, yy - backward[:, :, 1] * 0.5), axis=-1)
    warped_a = cv2.remap(a, map_a, None, cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=(0, 0, 0, 0))
    warped_b = cv2.remap(b, map_b, None, cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=(0, 0, 0, 0))
    alpha_a = warped_a[:, :, 3:4].astype(np.float32) / 255.0
    alpha_b = warped_b[:, :, 3:4].astype(np.float32) / 255.0
    # Average premultiplied colour and coverage to avoid dark fringes at cloud edges.
    premult_a = warped_a[:, :, :3].astype(np.float32) * alpha_a
    premult_b = warped_b[:, :, :3].astype(np.float32) * alpha_b
    alpha = (alpha_a + alpha_b) * 0.5
    premult = (premult_a + premult_b) * 0.5
    rgb = np.zeros_like(premult)
    np.divide(premult, alpha, out=rgb, where=alpha > 1e-5)
    result = np.dstack((np.clip(rgb, 0, 255), np.clip(alpha[:, :, 0] * 255, 0, 255))).astype(np.uint8)
    output.parent.mkdir(parents=True, exist_ok=True)
    if not cv2.imwrite(str(output), cv2.cvtColor(result, cv2.COLOR_RGBA2BGRA)):
        raise RuntimeError(f"Could not write cloud midpoint tile: {output}")
    return {
        "output": str(output), "cloud_pixels": int((result[:, :, 3] > 8).sum()),
        "method": "bidirectional Farneback optical-flow warp to temporal midpoint",
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--rain-first", type=Path, required=True)
    parser.add_argument("--rain-second", type=Path, required=True)
    parser.add_argument("--cloud-first", type=Path, required=True)
    parser.add_argument("--cloud-second", type=Path, required=True)
    parser.add_argument("--z", type=int, required=True)
    parser.add_argument("--x", type=int, required=True)
    parser.add_argument("--y", type=int, required=True)
    parser.add_argument("--out-dir", type=Path, required=True)
    args = parser.parse_args()
    if not 2 <= args.z <= 4 or not 0 <= args.x < (1 << args.z) or not 0 <= args.y < (1 << args.z):
        parser.error("Tile coordinates must be valid for zoom levels 2–4")
    rain = rain_midpoint_png(args.rain_first, args.rain_second, args.z, args.x, args.y, args.out_dir / "precipitation.png")
    cloud = cloud_midpoint_png(args.cloud_first, args.cloud_second, args.out_dir / "cloud_cover.png")
    print({"rainfall": rain, "cloud": cloud})
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
