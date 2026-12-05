#!/usr/bin/env python3
"""Run GaugeIQ's midpoint pipeline locally on the cPanel host."""
from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--request", type=Path, required=True)
    parser.add_argument("--cache-root", type=Path, required=True,
                        help="Absolute path to storage/weather-map-cache/eumetsat")
    args = parser.parse_args()

    user = os.environ.get("HSAF_FTP_USER", "")
    password = os.environ.get("HSAF_FTP_PASSWORD", "")
    if not user or not password:
        raise RuntimeError("HSAF FTP credentials are not configured in the GaugeIQ server configuration")

    request = json.loads(args.request.read_text(encoding="utf-8"))
    times = request.get("times")
    bounds = request.get("bounds")
    source_prepared_at = request.get("sourcePreparedAt")
    location_id = int(request.get("locationId", 0))
    job_id = str(request.get("jobId", ""))
    region_hash = str(request.get("regionHash", ""))
    if (len(times or []) != 4 or len(bounds or []) != 4 or
            len(source_prepared_at or []) != 4 or location_id not in (1, 2) or
            len(job_id) != 32 or len(region_hash) != 64):
        raise ValueError("The cPanel midpoint request is incomplete or invalid")

    cache_root = args.cache_root.resolve()
    incoming = cache_root / "midpoint-incoming" / str(location_id)
    incoming.mkdir(parents=True, exist_ok=True)
    final_package = incoming / job_id
    if (final_package / "manifest.json").is_file():
        print(f"Midpoint package already complete for job {job_id}; skipping")
        return 0
    if final_package.exists():
        raise RuntimeError(f"Refusing to overwrite an incomplete package: {final_package}")

    cloud_root = Path(tempfile.mkdtemp(prefix=f".gaugeiq-cloud-{location_id}-",
                                       dir=str(cache_root)))
    work_root = Path(tempfile.mkdtemp(prefix=f".gaugeiq-h60b-{location_id}-",
                                      dir=str(cache_root)))
    try:
        # Existing prepared cloud tiles are read directly from the same server cache.
        from datetime import datetime, timezone
        for value in times:
            parsed = datetime.fromisoformat(str(value).replace("Z", "+00:00"))
            if parsed.tzinfo is None:
                raise ValueError("Observation timestamps must include timezone information")
            key = parsed.astimezone(timezone.utc).strftime("%Y%m%d%H%M")
            source = cache_root / region_hash / key / "cloud_cover"
            if not source.is_dir():
                raise FileNotFoundError(f"Prepared cloud endpoint is missing on this server: {source}")
            shutil.copytree(source, cloud_root / key)

        rainfall_dir = work_root / "h60b"
        rainfall_dir.mkdir()
        subprocess.run([
            sys.executable, str(ROOT / "fetch_h60b_observations.py"),
            "--times", *(str(value) for value in times),
            "--out", str(rainfall_dir),
        ], check=True, env=os.environ.copy())
        rainfall_files = sorted(rainfall_dir.glob("*.nc.gz"))
        if len(rainfall_files) != 4:
            raise RuntimeError(f"Expected four exact H60B endpoint files, found {len(rainfall_files)}")

        output = work_root / "midpoint-package"
        subprocess.run([
            sys.executable, str(ROOT / "build_midpoint_sequence.py"),
            "--times", *(str(value) for value in times),
            "--rainfall-files", *(str(path) for path in rainfall_files),
            "--cloud-root", str(cloud_root),
            "--output", str(output),
            "--bounds", *(str(value) for value in bounds),
            "--min-zoom", "2", "--max-zoom", "4",
            "--job-id", job_id,
            "--location-id", str(location_id),
            "--region-hash", region_hash,
            "--source-prepared-at", *(str(value) for value in source_prepared_at),
        ], check=True, env=os.environ.copy())

        # The complete directory becomes visible to the PHP importer in one rename.
        output.rename(final_package)
        print(f"Built and staged all three midpoint frames locally for job {job_id}")
    finally:
        shutil.rmtree(cloud_root, ignore_errors=True)
        shutil.rmtree(work_root, ignore_errors=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
