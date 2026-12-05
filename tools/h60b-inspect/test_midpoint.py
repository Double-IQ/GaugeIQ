#!/usr/bin/env python3
"""Synthetic tests for the H60B numerical and cloud-motion midpoint generator."""
from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

import cv2
import numpy as np
from netCDF4 import Dataset

from generate_midpoint import cloud_midpoint_png, rain_midpoint_png

HEIGHT = 35785831.0
PROJECTION = "+proj=geos +a=6378169 +b=6356583.8 +lon_0=0 +h=35785831 +sweep=y"


def make_h60b(path: Path, rate: float) -> None:
    size = 32
    x_m = np.linspace(1_500_000, 4_500_000, size)
    y_m = np.linspace(7_500_000, 4_500_000, size)
    with Dataset(path, "w") as ds:
        ds.createDimension("y", size)
        ds.createDimension("x", size)
        ds.satellite_altitude = HEIGHT
        ds.gdal_projection = PROJECTION
        nx = ds.createVariable("nx", "f8", ("x",))
        ny = ds.createVariable("ny", "f8", ("y",))
        nx.units = "radian"
        ny.units = "radian"
        nx[:] = x_m / HEIGHT
        ny[:] = y_m / HEIGHT
        rr = ds.createVariable("rr", "i2", ("y", "x"), fill_value=-990)
        rr.units = "mm/h"
        rr.scale_factor = 0.1
        rr.add_offset = 0.0
        rr.set_auto_maskandscale(False)
        rr[:] = np.full((size, size), round(rate * 10), dtype=np.int16)


class MidpointTests(unittest.TestCase):
    def test_rainfall_is_interpolated_numerically_before_colour(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            first, second = root / "first.nc", root / "second.nc"
            make_h60b(first, 2.0)
            make_h60b(second, 6.0)
            output = root / "rain.png"
            report = rain_midpoint_png(first, second, 2, 2, 1, output)
            image = cv2.imread(str(output), cv2.IMREAD_UNCHANGED)
            self.assertTrue(output.is_file())
            self.assertEqual(report["method"], "per-pixel arithmetic mean of decoded H60B rr values")
            self.assertGreater(report["valid_pixels"], 0)
            # 4 mm/h belongs to the orange band in GaugeIQ's rainfall palette.
            self.assertGreater(report["visible_rain_pixels"], 0)
            visible = image[:, :, 3] > 0
            self.assertTrue(np.all(image[:, :, 1][visible] >= 140))

    def test_cloud_midpoint_preserves_an_identical_cloud_field(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            first, second = root / "cloud-a.png", root / "cloud-b.png"
            rgba = np.zeros((256, 256, 4), dtype=np.uint8)
            cv2.circle(rgba, (120, 128), 28, (220, 220, 220, 255), -1)
            cv2.imwrite(str(first), cv2.cvtColor(rgba, cv2.COLOR_RGBA2BGRA))
            cv2.imwrite(str(second), cv2.cvtColor(rgba, cv2.COLOR_RGBA2BGRA))
            output = root / "cloud-mid.png"
            report = cloud_midpoint_png(first, second, output)
            image = cv2.imread(str(output), cv2.IMREAD_UNCHANGED)
            self.assertEqual(report["method"], "bidirectional Farneback optical-flow warp to temporal midpoint")
            self.assertGreater(report["cloud_pixels"], 0)
            self.assertGreater(int((image[:, :, 3] > 8).sum()), 0)


if __name__ == "__main__":
    unittest.main(verbosity=2)
