#!/usr/bin/env python3
"""Decode recent MTG-LI L2 Lightning Flash BODY NetCDF chunks for GaugeIQ.

The decoder deliberately accepts already-downloaded NetCDF files. Authentication,
product discovery and the exact EUMDAC 4.0 download invocation are kept outside
this module until they can be integration-tested against an authenticated sample.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import math
import re
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Iterable

import numpy as np
from netCDF4 import Dataset, num2date

COLLECTION = "EO:EUM:DAT:0691"
WINDOW_MINUTES = 60
MAX_FUTURE_SECONDS = 60
MAX_DETECTIONS = 50000
# Bound the shared feed to the South African operational map envelope. This
# covers the current Cape Town/East London 4,000 km map footprints; the API
# applies each selected location's tighter bounds after download.
PUBLISH_BOUNDS = (-5.0, -45.0, 55.0, -20.0)  # west, south, east, north
REQUIRED_VARIABLES = ("flash_time", "latitude", "longitude")


def _utc(value: datetime) -> datetime:
    if value.tzinfo is None:
        return value.replace(tzinfo=timezone.utc)
    return value.astimezone(timezone.utc)


def _read_flash_variables(dataset: Dataset):
    # Operational MTG-LI BODY files expose "flashes" as a root dimension,
    # not as a NetCDF group. Keep group support for older/test fixtures.
    group = dataset.groups.get("flashes")
    variables = group.variables if group is not None else dataset.variables
    dimensions = group.dimensions if group is not None else dataset.dimensions
    if "flashes" not in dimensions:
        raise ValueError("NetCDF BODY file has no 'flashes' dimension")
    missing = [name for name in REQUIRED_VARIABLES if name not in variables]
    if missing:
        raise ValueError("Missing required flash variables: " + ", ".join(missing))
    return variables


def decode_files(files: Iterable[Path], now: datetime | None = None) -> list[dict]:
    now = _utc(now or datetime.now(timezone.utc))
    start = now - timedelta(minutes=WINDOW_MINUTES)
    future_limit = now + timedelta(seconds=MAX_FUTURE_SECONDS)
    detections: dict[str, dict] = {}

    candidates = sorted(Path(p) for p in files)
    # EUMETSAT distributes BODY detection chunks and a TRAIL statistics file.
    # Decode BODY only; generic filenames remain accepted for local fixtures.
    body_named = [p for p in candidates if "BODY" in p.name.upper()]
    if body_named:
        candidates = body_named

    for path in candidates:
        if not path.is_file() or path.suffix.lower() not in {".nc", ".nc4"}:
            continue
        with Dataset(path, "r") as dataset:
            variables = _read_flash_variables(dataset)
            times = variables["flash_time"]
            latitudes = variables["latitude"]
            longitudes = variables["longitude"]
            count = len(times)
            if len(latitudes) != count or len(longitudes) != count:
                raise ValueError(f"Inconsistent flash variable lengths in {path.name}")

            # netCDF4 applies the product's scale_factor/add_offset and fill-value
            # masking automatically. Do not manually scale the packed coordinates.
            decoded_times = num2date(
                times[:],
                units=getattr(times, "units", "seconds since 2000-01-01 00:00:00.0"),
                calendar=getattr(times, "calendar", "standard"),
                only_use_cftime_datetimes=False,
                only_use_python_datetimes=True,
            )
            optional_names = ("flash_id", "radiance", "number_of_events",
                              "number_of_groups", "flash_duration")
            optional = {name: variables[name][:] for name in optional_names
                        if name in variables}

            source_id = hashlib.blake2s(path.name.encode('utf-8'), digest_size=4).hexdigest()
            for index, raw_time in enumerate(decoded_times):
                if raw_time is None or np.ma.is_masked(raw_time):
                    continue
                stamp = _utc(raw_time)
                if stamp < start or stamp > future_limit:
                    continue
                lat = latitudes[index]
                lon = longitudes[index]
                if np.ma.is_masked(lat) or np.ma.is_masked(lon):
                    continue
                latitude, longitude = float(lat), float(lon)
                if not (math.isfinite(latitude) and math.isfinite(longitude)):
                    continue
                if not (-90 <= latitude <= 90 and -180 <= longitude <= 180):
                    continue
                west, south, east, north = PUBLISH_BOUNDS
                if not (west <= longitude <= east and south <= latitude <= north):
                    continue

                raw_id = optional.get("flash_id")
                flash_id = str(int(raw_id[index])) if raw_id is not None else str(index)
                # Flash IDs are product-scoped; include the source BODY filename.
                key = f"{path.name}:{flash_id}"
                # Keep the published payload lean enough for shared-host PHP
                # memory limits. The map uses only time, coordinates and
                # radiance; long source filenames and unused event statistics
                # multiplied memory use when PHP decoded the full global feed.
                item = {
                    "id": f"{source_id}:{flash_id}",
                    "time": stamp.isoformat(timespec="milliseconds").replace("+00:00", "Z"),
                    "latitude": round(latitude, 5),
                    "longitude": round(longitude, 5),
                }
                values = optional.get("radiance")
                if values is not None:
                    value = values[index]
                    if not getattr(value, "mask", False):
                        numeric = float(value)
                        if math.isfinite(numeric):
                            item["radiance"] = numeric
                detections[key] = item

    result = sorted(detections.values(), key=lambda item: item["time"], reverse=True)
    if len(result) > MAX_DETECTIONS:
        raise ValueError(f"Recent lightning result exceeds safety limit ({MAX_DETECTIONS})")
    return result


def source_coverage(files: Iterable[Path]) -> tuple[str | None, str | None]:
    candidates = sorted(Path(p) for p in files)
    body_named = [p for p in candidates if "BODY" in p.name.upper()]
    if body_named:
        candidates = body_named
    starts: list[datetime] = []
    ends: list[datetime] = []
    for path in candidates:
        if not path.is_file() or path.suffix.lower() not in {".nc", ".nc4"}:
            continue
        with Dataset(path, "r") as dataset:
            for attribute, values in (("time_coverage_start", starts), ("time_coverage_end", ends)):
                raw = getattr(dataset, attribute, None)
                if raw:
                    try:
                        text = str(raw).strip()
                        if re.fullmatch(r"\\d{14}", text):
                            parsed = datetime.strptime(text, "%Y%m%d%H%M%S")
                        else:
                            parsed = datetime.fromisoformat(text.replace("Z", "+00:00"))
                        values.append(_utc(parsed))
                    except ValueError:
                        continue
    earliest = min(starts).isoformat(timespec="seconds").replace("+00:00", "Z") if starts else None
    latest = max(ends).isoformat(timespec="seconds").replace("+00:00", "Z") if ends else None
    return earliest, latest


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input-dir", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--now-utc", help="Deterministic UTC ISO timestamp for tests")
    args = parser.parse_args()

    now = datetime.fromisoformat(args.now_utc.replace("Z", "+00:00")) if args.now_utc else datetime.now(timezone.utc)
    files = list(args.input_dir.rglob("*.nc")) + list(args.input_dir.rglob("*.nc4"))
    detections = decode_files(files, now)
    coverage_start, coverage_end = source_coverage(files)
    payload = {
        "schema_version": 1,
        "source": "EUMETSAT MTG-LI Level 2 Lightning Flashes",
        "collection": COLLECTION,
        "generated_at": _utc(now).isoformat(timespec="seconds").replace("+00:00", "Z"),
        "source_coverage_start": coverage_start,
        "source_coverage_end": coverage_end,
        "window_minutes": WINDOW_MINUTES,
        "count": len(detections),
        "detections": detections,
    }
    args.output.parent.mkdir(parents=True, exist_ok=True)
    temporary = args.output.with_suffix(args.output.suffix + ".tmp")
    temporary.write_text(json.dumps(payload, separators=(",", ":"), allow_nan=False) + "\n", encoding="utf-8")
    temporary.replace(args.output)
    print(f"Decoded {len(detections)} observed flashes from {len(files)} NetCDF files.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
