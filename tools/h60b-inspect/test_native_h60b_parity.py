#!/usr/bin/env python3
"""Compare the cPanel native H60B decoder against the Python reference exporter."""
from __future__ import annotations

import gzip
import struct
import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
from netCDF4 import Dataset

ROOT = Path(__file__).resolve().parents[2]
DECODER = ROOT / "tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
REFERENCE = ROOT / "tools/h60b-inspect/export_h60b_native_grid.py"
MAGIC = b"GIQH60B1"
RECORD = np.dtype([("lat", "<f4"), ("lon", "<f4"), ("rate", "<f4"), ("qind", "<f4")])
PROJECTION = "+proj=geos +h=35785831 +lon_0=0 +sweep=y +ellps=WGS84 +units=m +no_defs"


def read_grid(path: Path):
    with gzip.open(path, "rb") as stream:
        header = stream.read(20)
        if len(header) != 20 or header[:8] != MAGIC:
            raise AssertionError(f"Invalid GIQH60B1 header: {path}")
        epoch, count = struct.unpack("<QI", header[8:])
        payload = stream.read()
    if len(payload) != count * RECORD.itemsize:
        raise AssertionError(f"Record payload length mismatch: {path}")
    return epoch, np.frombuffer(payload, dtype=RECORD).copy()


def create_fixture(path: Path):
    with Dataset(path, "w", format="NETCDF4") as ds:
        ds.createDimension("y", 2)
        ds.createDimension("x", 2)
        rr = ds.createVariable("rr", "f4", ("y", "x"))
        qind = ds.createVariable("qind", "f4", ("y", "x"))
        nx = ds.createVariable("nx", "f8", ("x",))
        ny = ds.createVariable("ny", "f8", ("y",))
        rr[:] = np.array([[1, 2], [3, -999]], dtype=np.float32)
        qind[:] = np.array([[10, 20], [-999, 40]], dtype=np.float32)
        rr.scale_factor = np.float32(0.1)
        rr.add_offset = np.float32(0.0)
        rr.setncattr("_FillValue", np.float32(-999)) if False else None
        # _FillValue must be supplied at variable creation time in netCDF4.
        nx[:] = np.array([0.0, 0.001], dtype=np.float64)
        ny[:] = np.array([0.0, -0.001], dtype=np.float64)
        ds.satellite_altitude = np.float64(35785831.0)
        ds.gdal_projection = PROJECTION


def main() -> int:
    if not DECODER.is_file() or not DECODER.stat().st_mode & 0o111:
        raise SystemExit(f"Native H60B decoder missing or not executable: {DECODER}")
    with tempfile.TemporaryDirectory(prefix="gaugeiq-h60b-parity-") as temporary:
        root = Path(temporary)
        source = root / "H60B_20261222_1200_fixture.nc"
        # Define the fill marker during variable creation.
        with Dataset(source, "w", format="NETCDF4") as ds:
            ds.createDimension("y", 2)
            ds.createDimension("x", 2)
            rr = ds.createVariable("rr", "f4", ("y", "x"), fill_value=np.float32(-999))
            qind = ds.createVariable("qind", "f4", ("y", "x"), fill_value=np.float32(-999))
            nx = ds.createVariable("nx", "f8", ("x",))
            ny = ds.createVariable("ny", "f8", ("y",))
            rr.set_auto_maskandscale(False)
            qind.set_auto_maskandscale(False)
            rr[:] = np.array([[1, 2], [3, -999]], dtype=np.float32)
            qind[:] = np.array([[10, 20], [-999, 40]], dtype=np.float32)
            rr.scale_factor = np.float32(0.1)
            rr.add_offset = np.float32(0.0)
            nx[:] = np.array([0.0, 0.001], dtype=np.float64)
            ny[:] = np.array([0.0, -0.001], dtype=np.float64)
            ds.satellite_altitude = np.float64(35785831.0)
            ds.gdal_projection = PROJECTION

        native_dir = root / "native"
        reference_dir = root / "reference"
        subprocess.run([str(DECODER), str(source), str(native_dir), "0.2"], check=True)
        subprocess.run([sys.executable, str(REFERENCE), str(source), "--out", str(reference_dir), "--threshold", "0.2"], check=True)

        native_epoch, native = read_grid(native_dir / "latest.h60b.gz")
        reference_epoch, reference = read_grid(reference_dir / "latest.h60b.gz")
        if native_epoch != reference_epoch:
            raise AssertionError(f"Timestamp mismatch: native={native_epoch}, reference={reference_epoch}")
        if len(native) != 1 or len(reference) != 1:
            raise AssertionError(f"Expected exactly one wet pixel after threshold/missing filters: native={len(native)}, reference={len(reference)}")
        for field in ("lat", "lon", "rate", "qind"):
            if not np.allclose(native[field], reference[field], rtol=0, atol=1e-4):
                raise AssertionError(f"{field} parity mismatch: native={native[field]}, reference={reference[field]}")
        if float(native["rate"][0]) < 0.2 or float(native["qind"][0]) != 20.0:
            raise AssertionError(f"Unexpected native record: {native[0]}")
        print("PASS: native H60B decoder matches the Python reference exporter for timestamp, threshold, fill values, scale/offset, qind and geolocation.")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
