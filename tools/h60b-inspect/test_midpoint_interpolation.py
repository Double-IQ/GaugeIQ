#!/usr/bin/env python3
"""Small deterministic regression tests for the midpoint processing workers."""
from __future__ import annotations

import gzip
import json
import subprocess
import sys
import tempfile
from pathlib import Path

import cv2
import numpy as np
import rasterio
from netCDF4 import Dataset
from PIL import Image

ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT))
from build_midpoint_sequence import build as build_midpoint_sequence
from render_rainfall_tiles import colourise as colourise_rainfall


def make_h60b(path: Path, values: np.ndarray) -> None:
    with Dataset(str(path), "w") as ds:
        ds.createDimension("y", values.shape[0])
        ds.createDimension("x", values.shape[1])
        nx = ds.createVariable("nx", "f8", ("x",))
        ny = ds.createVariable("ny", "f8", ("y",))
        nx.units = "radian"
        ny.units = "radian"
        nx[:] = np.linspace(-0.05, 0.05, values.shape[1])
        ny[:] = np.linspace(0.05, -0.05, values.shape[0])
        rr = ds.createVariable("rr", "i2", ("y", "x"), fill_value=-990)
        rr.units = "mm/h"
        rr.scale_factor = 0.1
        rr.add_offset = 0.0
        rr.set_auto_maskandscale(False)
        rr[:] = values
        ds.satellite_altitude = 35785831.0
        ds.gdal_projection = (
            "+proj=geos +a=6378169 +b=6356583.8 +lon_0=0 "
            "+h=35785831 +sweep=y"
        )


def test_numeric_rainfall_midpoint(tmp: Path) -> None:
    first, second = tmp / "first.nc", tmp / "second.nc"
    make_h60b(first, np.array([[10, 20], [30, -990]], dtype=np.int16))
    make_h60b(second, np.array([[30, 40], [50, 60]], dtype=np.int16))
    # Exercise the same gzip input path used by the H-SAF FTP product.
    compressed = tmp / "second.nc.gz"
    with second.open("rb") as src, gzip.open(compressed, "wb") as dst:
        dst.write(src.read())
    output = tmp / "midpoint.tif"
    subprocess.run([
        sys.executable, str(ROOT / "interpolate_h60b_midpoint.py"),
        str(first), str(compressed), "--out", str(output),
    ], check=True)
    with rasterio.open(output) as ds:
        actual = ds.read(1)
        assert np.isclose(actual[0, 0], 2.0)
        assert np.isclose(actual[0, 1], 3.0)
        assert np.isclose(actual[1, 0], 4.0)
        assert actual[1, 1] == ds.nodata


def test_cloud_motion_midpoint(tmp: Path) -> None:
    a = np.zeros((64, 64, 4), dtype=np.uint8)
    b = np.zeros_like(a)
    a[20:32, 10:22, :3] = 220
    b[20:32, 18:30, :3] = 220
    a[20:32, 10:22, 3] = 255
    b[20:32, 18:30, 3] = 255
    a_path, b_path, output = tmp / "a.png", tmp / "b.png", tmp / "cloud-mid.png"
    cv2.imwrite(str(a_path), cv2.cvtColor(a, cv2.COLOR_RGBA2BGRA))
    cv2.imwrite(str(b_path), cv2.cvtColor(b, cv2.COLOR_RGBA2BGRA))
    subprocess.run([
        sys.executable, str(ROOT / "interpolate_cloud_midpoint.py"),
        str(a_path), str(b_path), "--out", str(output),
    ], check=True)
    result = cv2.imread(str(output), cv2.IMREAD_UNCHANGED)
    assert result is not None and result.shape == a.shape
    with Image.open(output) as saved:
        assert saved.format == "PNG" and saved.mode == "RGBA"
        assert saved.size == (64, 64)
    # The moving feature should be represented around the temporal midpoint,
    # rather than remain solely at either endpoint's original position.
    alpha = result[:, :, 3]
    assert alpha[20:32, 12:28].max() > 0



def test_complete_three_frame_sequence(tmp: Path) -> None:
    times = [
        "2026-12-05T10:00:00Z",
        "2026-12-05T11:00:00Z",
        "2026-12-05T12:00:00Z",
        "2026-12-05T13:00:00Z",
    ]
    rainfall_files = []
    cloud_root = tmp / "cloud-endpoints"
    for index, value in enumerate(times):
        rainfall = tmp / f"endpoint-{index}.nc"
        make_h60b(rainfall, np.full((8, 8), 10 + index * 10, dtype=np.int16))
        rainfall_files.append(rainfall)

        key = value[0:4] + value[5:7] + value[8:10] + value[11:13] + value[14:16]
        tile_dir = cloud_root / key / "2" / "1"
        tile_dir.mkdir(parents=True, exist_ok=True)
        cloud = np.zeros((64, 64, 4), dtype=np.uint8)
        cloud[20:32, 10 + index:22 + index, :3] = 180
        cloud[20:32, 10 + index:22 + index, 3] = 255
        cv2.imwrite(str(tile_dir / "2.png"), cv2.cvtColor(cloud, cv2.COLOR_RGBA2BGRA))

    output = tmp / "complete-seven-frame-set"
    manifest = build_midpoint_sequence(times, rainfall_files, cloud_root, output, (-10.0, -10.0, -9.0, -9.0), 2, 2)
    assert len(manifest["sourceObservations"]) == 4
    frames = manifest["interpolatedFrames"]
    assert len(frames) == 3
    assert [frame["time"] for frame in frames] == [
        "2026-12-05T10:30:00Z",
        "2026-12-05T11:30:00Z",
        "2026-12-05T12:30:00Z",
    ]
    assert all(frame["type"] == "interpolated" for frame in frames)
    assert all(frame["fraction"] == 0.5 for frame in frames)
    assert all(frame["cloudTileCount"] == 1 for frame in frames)
    assert all((output / frame["rainfallRaster"]).is_file() for frame in frames)
    assert all(frame["rainfallTileCount"] > 0 for frame in frames)
    assert all(any((output / frame["rainfallTileDirectory"]).rglob("*.png")) for frame in frames)
    assert all((output / frame["cloudTileDirectory"] / "2" / "1" / "2.png").is_file()
               for frame in frames)
    saved = json.loads((output / "manifest.json").read_text(encoding="utf-8"))
    assert saved == manifest


def test_rainfall_colour_scale() -> None:
    values = np.array([[0.1, 0.2, 1.5, 3.0, 7.0, 12.0, -9999.0]], dtype=np.float32)
    rgba = colourise_rainfall(values, -9999.0)
    assert rgba[0, 0, 3] == 0
    assert tuple(rgba[0, 1]) == (0, 229, 255, 255)
    assert tuple(rgba[0, 2]) == (166, 255, 0, 255)
    assert tuple(rgba[0, 3]) == (255, 140, 0, 255)
    assert tuple(rgba[0, 4]) == (255, 208, 0, 255)
    assert tuple(rgba[0, 5]) == (255, 48, 48, 255)
    assert rgba[0, 6, 3] == 0

def main() -> None:
    with tempfile.TemporaryDirectory(prefix="gaugeiq-midpoint-test-") as directory:
        tmp = Path(directory)
        test_numeric_rainfall_midpoint(tmp)
        test_rainfall_colour_scale()
        test_cloud_motion_midpoint(tmp)
        test_complete_three_frame_sequence(tmp)
    print("H60B numeric, GaugeIQ rain palette, cloud optical-flow, and complete three-midpoint sequence tests passed.")


if __name__ == "__main__":
    main()
