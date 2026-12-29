import json
import shlex
import subprocess
from datetime import datetime
from pathlib import Path

from decode_lightning import decode_files, source_coverage
from test_decode_lightning import make_sample


def build_native(source: Path, output: Path):
    flags = shlex.split(subprocess.check_output(["pkg-config", "--cflags", "--libs", "netcdf"], text=True))
    subprocess.run(
        ["gcc", "-O2", "-std=c11", "-Wall", "-Wextra", "-Werror", str(source), "-o", str(output), *flags, "-lm"],
        check=True,
    )


def test_native_decoder_matches_python_reference(tmp_path):
    repo_root = Path(__file__).resolve().parents[2]
    source = repo_root / "tools" / "mtg-lightning" / "decode_lightning.c"
    binary = tmp_path / "decode_lightning"
    build_native(source, binary)

    body = tmp_path / "sample-BODY.nc"
    make_sample(body)
    from netCDF4 import Dataset
    with Dataset(body, "a") as root:
        root.time_coverage_start = "2026-12-18T11:50:00Z"
        root.time_coverage_end = "2026-12-18T12:00:00Z"
        radiance = root.createVariable("radiance", "f4", ("flashes",), fill_value=-9999)
        radiance[:] = [1.25, 2.5, -9999, 3.75, 4.5]

    body2 = tmp_path / "sample2-BODY.nc"
    make_sample(body2)
    with Dataset(body2, "a") as root:
        root.time_coverage_start = "20261218120000"
        root.time_coverage_end = "20261218121000"

    trail = tmp_path / "sample-TRAIL.nc"
    with Dataset(trail, "w", format="NETCDF4") as root:
        root.createDimension("time_bins", 2)
        root.createVariable("l2_flashes_per_second", "u2", ("time_bins",))[:] = [0, 0]
        root.time_coverage_start = "20261218000000"
        root.time_coverage_end = "20261219000000"

    now = "2026-12-18T12:05:00Z"
    output = tmp_path / "latest.json"
    subprocess.run([str(binary), "--input-dir", str(tmp_path), "--output", str(output), "--now-utc", now], check=True)
    native = json.loads(output.read_text())
    python_detections = decode_files([body, body2, trail], datetime.fromisoformat(now.replace("Z", "+00:00")))
    coverage = source_coverage([body, body2, trail])

    assert native["schema_version"] == 1
    assert native["source"] == "EUMETSAT MTG-LI Level 2 Lightning Flashes"
    assert native["collection"] == "EO:EUM:DAT:0691"
    assert native["generated_at"] == now
    assert (native["source_coverage_start"], native["source_coverage_end"]) == coverage
    assert native["window_minutes"] == 60
    assert native["count"] == len(python_detections) == 8
    assert native["detections"] == python_detections

def test_native_decoder_masks_netcdf_default_fill_value(tmp_path):
    repo_root = Path(__file__).resolve().parents[2]
    source = repo_root / "tools" / "mtg-lightning" / "decode_lightning.c"
    binary = tmp_path / "decode_lightning"
    build_native(source, binary)

    from netCDF4 import Dataset
    body = tmp_path / "default-fill-BODY.nc"
    with Dataset(body, "w", format="NETCDF4") as root:
        root.createDimension("flashes", 1)
        time = root.createVariable("flash_time", "f8", ("flashes",))
        time.units = "seconds since 2000-01-01 00:00:00.0"
        time.calendar = "standard"
        time[:] = [850910400]
        # Leave latitude unwritten so NetCDF supplies its type's default fill value.
        root.createVariable("latitude", "f8", ("flashes",))
        longitude = root.createVariable("longitude", "f8", ("flashes",))
        longitude[:] = [27.5]

    now = "2026-12-18T12:05:00Z"
    output = tmp_path / "nested" / "runtime" / "latest.json"
    subprocess.run([str(binary), "--input-dir", str(tmp_path), "--output", str(output), "--now-utc", now], check=True)
    native = json.loads(output.read_text())
    python_result = decode_files([body], datetime.fromisoformat(now.replace("Z", "+00:00")))
    assert python_result == []
    assert native["count"] == 0
    assert native["detections"] == []
