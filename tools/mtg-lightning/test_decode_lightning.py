from datetime import datetime, timezone
from pathlib import Path
import re

import numpy as np
from netCDF4 import Dataset

from decode_lightning import decode_files, source_coverage


def make_sample(path: Path):
    with Dataset(path, "w", format="NETCDF4") as root:
        root.createDimension("flashes", 5)
        time = root.createVariable("flash_time", "f8", ("flashes",))
        time.units = "seconds since 2000-01-01 00:00:00.0"
        time.calendar = "standard"
        time[:] = [850910400, 850909800, 850908400, 850907800, 850906000]  # 12:00, 11:50, 11:26:40, 11:16:40, 10:46:40
        lat = root.createVariable("latitude", "i2", ("flashes",), fill_value=-32767)
        lat.scale_factor = np.float32(0.00275)
        lat.set_auto_scale(False)
        lat.add_offset = np.float32(0)
        lat[:] = np.array([-12000, -11900, -11800, -11700, -11600], dtype="i2")
        lon = root.createVariable("longitude", "i2", ("flashes",), fill_value=-32767)
        lon.scale_factor = np.float32(0.00275)
        lon.set_auto_scale(False)
        lon.add_offset = np.float32(0)
        lon[:] = np.array([10000, 10100, 10200, 10300, 10400], dtype="i2")
        ids = root.createVariable("flash_id", "u4", ("flashes",))
        ids[:] = [11, 12, 13, 14, 15]


def test_decoder_keeps_only_last_60_minutes_and_applies_packed_scaling(tmp_path):
    source = tmp_path / "sample.nc"
    make_sample(source)
    now = datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc)
    result = decode_files([source], now)
    assert len(result) == 4
    assert re.fullmatch(r"[0-9a-f]{8}:11", result[0]["id"])
    assert result[0]["latitude"] == -33.0
    assert result[0]["longitude"] == 27.5


def test_decoder_rejects_missing_flashes_dimension(tmp_path):
    source = tmp_path / "invalid.nc"
    with Dataset(source, "w", format="NETCDF4"):
        pass
    try:
        decode_files([source], datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc))
    except ValueError as error:
        assert "flashes" in str(error)
    else:
        raise AssertionError("Expected missing flashes group to fail")



def test_decoder_uses_body_chunk_and_reads_source_coverage(tmp_path):
    body = tmp_path / "sample-BODY.nc"
    body2 = tmp_path / "sample2-BODY.nc"
    trail = tmp_path / "sample-TRAIL.nc"
    make_sample(body)
    make_sample(body2)
    with Dataset(body, "a") as root:
        root.time_coverage_start = "20261218115000"
        root.time_coverage_end = "20261218120000"
    with Dataset(body2, "a") as root:
        root.time_coverage_start = "20261218120000"
        root.time_coverage_end = "20261218121000"
    with Dataset(trail, "w", format="NETCDF4") as root:
        root.createDimension("time_bins", 2)
        root.createVariable("l2_flashes_per_second", "u2", ("time_bins",))[:] = [0, 0]

    now = datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc)
    result = decode_files([body, body2, trail], now)
    assert len(result) == 8
    assert len({item["id"] for item in result}) == 8
    assert all(len(item["id"]) < 24 for item in result)
    start, end = source_coverage([body, body2, trail])
    assert start == "2026-12-18T11:50:00Z"
    assert end == "2026-12-18T12:10:00Z"

def test_source_coverage_accepts_iso8601_metadata(tmp_path):
    body = tmp_path / "iso-BODY.nc"
    make_sample(body)
    with Dataset(body, "a") as root:
        root.time_coverage_start = "2026-12-18T11:50:00Z"
        root.time_coverage_end = "2026-12-18T12:10:00Z"
    assert source_coverage([body]) == (
        "2026-12-18T11:50:00Z",
        "2026-12-18T12:10:00Z",
    )


def test_decoder_excludes_flashes_outside_operational_map_envelope(tmp_path):
    source = tmp_path / "outside-region-BODY.nc"
    with Dataset(source, "w", format="NETCDF4") as root:
        root.createDimension("flashes", 1)
        time = root.createVariable("flash_time", "f8", ("flashes",))
        time.units = "seconds since 2000-01-01 00:00:00.0"
        time.calendar = "standard"
        time[:] = [850910400]
        lat = root.createVariable("latitude", "f8", ("flashes",))
        lat[:] = [10.0]
        lon = root.createVariable("longitude", "f8", ("flashes",))
        lon[:] = [80.0]

    now = datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc)
    assert decode_files([source], now) == []
