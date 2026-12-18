from datetime import datetime, timezone
from pathlib import Path

import numpy as np
from netCDF4 import Dataset

from decode_lightning import decode_files


def make_sample(path: Path):
    with Dataset(path, "w", format="NETCDF4") as root:
        group = root.createGroup("flashes")
        group.createDimension("flashes", 3)
        time = group.createVariable("flash_time", "f8", ("flashes",))
        time.units = "seconds since 2000-01-01 00:00:00.0"
        time.calendar = "standard"
        time[:] = [850910400, 850909800, 850908400]  # 2026-12-18 12:00, 11:50, older
        lat = group.createVariable("latitude", "i2", ("flashes",), fill_value=-32767)
        lat.scale_factor = np.float32(0.00275)
        lat.set_auto_scale(False)
        lat.add_offset = np.float32(0)
        lat[:] = np.array([-12000, -11900, -11800], dtype="i2")
        lon = group.createVariable("longitude", "i2", ("flashes",), fill_value=-32767)
        lon.scale_factor = np.float32(0.00275)
        lon.set_auto_scale(False)
        lon.add_offset = np.float32(0)
        lon[:] = np.array([10000, 10100, 10200], dtype="i2")
        ids = group.createVariable("flash_id", "u4", ("flashes",))
        ids[:] = [11, 12, 13]


def test_decoder_keeps_only_last_30_minutes_and_applies_packed_scaling(tmp_path):
    source = tmp_path / "sample.nc"
    make_sample(source)
    now = datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc)
    result = decode_files([source], now)
    assert len(result) == 2
    assert result[0]["id"] == "sample.nc:11"
    assert result[0]["latitude"] == -33.0
    assert result[0]["longitude"] == 27.5


def test_decoder_rejects_missing_flashes_group(tmp_path):
    source = tmp_path / "invalid.nc"
    with Dataset(source, "w", format="NETCDF4"):
        pass
    try:
        decode_files([source], datetime(2026, 12, 18, 12, 5, tzinfo=timezone.utc))
    except ValueError as error:
        assert "flashes" in str(error)
    else:
        raise AssertionError("Expected missing flashes group to fail")
