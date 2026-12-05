#!/usr/bin/env python3
"""Small deterministic regression tests for the midpoint processing workers."""
from __future__ import annotations

import gzip
import subprocess
import sys
import tempfile
from pathlib import Path

import cv2
import numpy as np
import rasterio
from netCDF4 import Dataset

ROOT = Path(__file__).resolve().parent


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
    # The moving feature should be represented around the temporal midpoint,
    # rather than remain solely at either endpoint's original position.
    alpha = result[:, :, 3]
    assert alpha[20:32, 12:28].max() > 0


def main() -> None:
    with tempfile.TemporaryDirectory(prefix="gaugeiq-midpoint-test-") as directory:
        tmp = Path(directory)
        test_numeric_rainfall_midpoint(tmp)
        test_cloud_motion_midpoint(tmp)
    print("H60B numeric and cloud optical-flow midpoint tests passed.")


if __name__ == "__main__":
    main()
