#!/usr/bin/env python3
"""Build the three synthetic frames between four genuine EUMETSAT observations.

Input layout:
  cloud_root/<UTC timestamp key>/<z>/<x>/<y>.png
where the timestamp key is YYYYmmddHHMM (for example 202612051015).

The script stages all outputs in a temporary sibling directory and publishes
the output directory only after all three rainfall rasters and every matching
cloud tile have been generated. It never downloads source observations.
"""
from __future__ import annotations

import argparse
import json
import shutil
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path


ROOT = Path(__file__).resolve().parent
RAIN_WORKER = ROOT / "interpolate_h60b_midpoint.py"
CLOUD_WORKER = ROOT / "interpolate_cloud_midpoint.py"
TILE_RENDERER = ROOT / "render_rainfall_tiles.py"


def parse_time(value: str) -> datetime:
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if parsed.tzinfo is None:
        raise ValueError(f"Timestamp must include a timezone: {value}")
    return parsed.astimezone(timezone.utc)


def time_key(value: datetime) -> str:
    return value.strftime("%Y%m%d%H%M")


def run(command: list[str]) -> None:
    subprocess.run(command, check=True)


def build(times: list[str], rainfall_files: list[Path],
          cloud_root: Path, output: Path, bounds: tuple[float, float, float, float],
          min_zoom: int = 2, max_zoom: int = 4, job_id: str = '',
          location_id: int = 1, region_hash: str = '',
          source_prepared_at: list[str] | None = None) -> dict:
    if len(times) != 4 or len(rainfall_files) != 4:
        raise ValueError("Exactly four genuine endpoint times and H60B files are required")
    parsed = [parse_time(value) for value in times]
    if any(parsed[index] >= parsed[index + 1] for index in range(3)):
        raise ValueError("Endpoint timestamps must be strictly chronological")
    if len({time_key(value) for value in parsed}) != 4:
        raise ValueError("Endpoint timestamps must be unique to the minute")
    for source in rainfall_files:
        if not source.is_file():
            raise FileNotFoundError(f"Missing H60B endpoint: {source}")

    cloud_dirs = [cloud_root / time_key(value) for value in parsed]
    tile_sets = []
    for directory in cloud_dirs:
        if not directory.is_dir():
            raise FileNotFoundError(f"Missing cloud endpoint directory: {directory}")
        tile_sets.append({p.relative_to(directory) for p in directory.rglob("*.png") if p.is_file()})
    if not tile_sets[0]:
        raise ValueError("Cloud endpoint directories contain no PNG tiles")
    if any(tiles != tile_sets[0] for tiles in tile_sets[1:]):
        raise ValueError("All four cloud endpoints must contain exactly the same tile paths")

    output = output.resolve()
    if output.exists():
        raise FileExistsError(f"Output already exists; refusing to replace it: {output}")
    output.parent.mkdir(parents=True, exist_ok=True)
    staging = Path(tempfile.mkdtemp(prefix=f".{output.name}.staging-", dir=output.parent))
    frames = []
    try:
        for index in range(3):
            earlier = parsed[index]
            later = parsed[index + 1]
            midpoint = earlier + (later - earlier) / 2
            key = time_key(midpoint)
            rainfall_out = staging / "rainfall" / f"{key}.tif"
            run([
                sys.executable, str(RAIN_WORKER),
                str(rainfall_files[index]), str(rainfall_files[index + 1]),
                "--out", str(rainfall_out), "--fraction", "0.5",
            ])

            rainfall_tile_dir = staging / "precipitation" / key
            run([
                sys.executable, str(TILE_RENDERER), str(rainfall_out),
                "--out", str(rainfall_tile_dir),
                "--bounds", *(str(value) for value in bounds),
                "--min-zoom", str(min_zoom), "--max-zoom", str(max_zoom),
            ])

            cloud_out_dir = staging / "cloud_cover" / key
            tile_count = 0
            for relative in sorted(tile_sets[0], key=lambda item: item.as_posix()):
                source_a = cloud_dirs[index] / relative
                source_b = cloud_dirs[index + 1] / relative
                target = cloud_out_dir / relative
                run([
                    sys.executable, str(CLOUD_WORKER),
                    str(source_a), str(source_b),
                    "--out", str(target), "--fraction", "0.5",
                ])
                tile_count += 1

            rainfall_tiles = {
                path.relative_to(rainfall_tile_dir)
                for path in rainfall_tile_dir.rglob("*.png") if path.is_file()
            }
            cloud_tiles = {
                path.relative_to(cloud_out_dir)
                for path in cloud_out_dir.rglob("*.png") if path.is_file()
            }
            if not rainfall_tiles or rainfall_tiles != cloud_tiles:
                raise RuntimeError(
                    f"Rainfall/cloud midpoint tile coverage differs at {key}: "
                    f"{len(rainfall_tiles)} rain tiles, {len(cloud_tiles)} cloud tiles"
                )

            frames.append({
                "type": "interpolated",
                "time": midpoint.isoformat(timespec="seconds").replace("+00:00", "Z"),
                "sourceStart": earlier.isoformat(timespec="seconds").replace("+00:00", "Z"),
                "sourceEnd": later.isoformat(timespec="seconds").replace("+00:00", "Z"),
                "fraction": 0.5,
                "rainfallRaster": f"rainfall/{key}.tif",
                "rainfallTileDirectory": f"precipitation/{key}",
                "rainfallTileCount": sum(1 for _ in rainfall_tile_dir.rglob("*.png")),
                "cloudTileDirectory": f"cloud_cover/{key}",
                "cloudTileCount": tile_count,
            })

        manifest = {
            "schemaVersion": 1,
            "source": "EUMETSAT MSG / H-SAF H60B",
            "frameType": "synthetic_temporal_midpoint",
            "jobId": job_id,
            "locationId": location_id,
            "regionHash": region_hash,
            "regionBounds": list(bounds),
            "minZoom": min_zoom,
            "maxZoom": max_zoom,
            "sourceObservations": [
                {"time": value.isoformat(timespec="seconds").replace("+00:00", "Z")}
                for value in parsed
            ],
            "sourcePreparedAt": list(source_prepared_at or []),
            "interpolatedFrames": frames,
            "note": "Synthetic frames are interpolated products, not additional satellite observations.",
        }
        manifest_path = staging / "manifest.json"
        manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        staging.rename(output)
        return manifest
    except Exception:
        shutil.rmtree(staging, ignore_errors=True)
        raise


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--times", nargs=4, required=True,
                        metavar=("T0", "T1", "T2", "T3"),
                        help="Four chronological, timezone-qualified genuine observation timestamps")
    parser.add_argument("--rainfall-files", nargs=4, required=True, type=Path,
                        metavar=("H60B0", "H60B1", "H60B2", "H60B3"),
                        help="The four already-downloaded H-SAF H60B endpoint files")
    parser.add_argument("--cloud-root", type=Path, required=True,
                        help="Directory containing one YYYYmmddHHMM subdirectory per endpoint")
    parser.add_argument("--output", type=Path, required=True,
                        help="New output directory; it must not already exist")
    parser.add_argument("--bounds", nargs=4, type=float, required=True,
                        metavar=("WEST", "SOUTH", "EAST", "NORTH"),
                        help="The current server-configured region bounds")
    parser.add_argument("--min-zoom", type=int, default=2)
    parser.add_argument("--max-zoom", type=int, default=4)
    parser.add_argument("--job-id", default="")
    parser.add_argument("--location-id", type=int, default=1)
    parser.add_argument("--region-hash", default="")
    parser.add_argument("--source-prepared-at", nargs=4, default=[])
    args = parser.parse_args()
    manifest = build(args.times, args.rainfall_files, args.cloud_root, args.output,
                     tuple(args.bounds), args.min_zoom, args.max_zoom,
                     args.job_id, args.location_id, args.region_hash,
                     args.source_prepared_at)
    print(f"Published {len(manifest['interpolatedFrames'])} midpoint frames to {args.output}")
    for frame in manifest["interpolatedFrames"]:
        print(f"{frame['time']} · {frame['rainfallTileCount']} rain tiles · {frame['cloudTileCount']} cloud tiles · {frame['sourceStart']} → {frame['sourceEnd']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
