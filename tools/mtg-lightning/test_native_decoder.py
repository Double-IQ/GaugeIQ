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
        root.time_coverage_start = "20261218115000"
        root.time_coverage_end = "20261218120000"
        radiance = root.createVariable("radiance", "f4", ("flashes",), fill_value=-9999)
        radiance[:] = [1.25, 2.5, -9999]

    trail = tmp_path / "sample-TRAIL.nc"
    with Dataset(trail, "w", format="NETCDF4") as root:
        root.createDimension("time_bins", 2)
        root.createVariable("l2_flashes_per_second", "u2", ("time_bins",))[:] = [0, 0]

    now = "2026-12-18T12:05:00Z"
    output = tmp_path / "latest.json"
    subprocess.run([str(binary), "--input-dir", str(tmp_path), "--output", str(output), "--now-utc", now], check=True)
    native = json.loads(output.read_text())
    python_detections = decode_files([body, trail], datetime.fromisoformat(now.replace("Z", "+00:00")))
    coverage = source_coverage([body, trail])

    assert native["schema_version"] == 1
    assert native["source"] == "EUMETSAT MTG-LI Level 2 Lightning Flashes"
    assert native["collection"] == "EO:EUM:DAT:0691"
    assert native["generated_at"] == now
    assert (native["source_coverage_start"], native["source_coverage_end"]) == coverage
    assert native["window_minutes"] == 30
    assert native["count"] == len(python_detections) == 2
    assert native["detections"] == python_detections
