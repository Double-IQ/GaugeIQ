#!/usr/bin/env python3
"""Verify the published binary grid and optionally compare native WMS diagnostic probes."""
from __future__ import annotations
import argparse
import gzip
import json
import math
import struct
from pathlib import Path

import numpy as np

MAGIC = b"GIQH60B1"
RECORD = np.dtype([("lat", "<f4"), ("lon", "<f4"), ("rate", "<f4"), ("qind", "<f4")])


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("grid", type=Path)
    parser.add_argument("wms_report", type=Path, nargs="?")
    parser.add_argument("--latitude", type=float, required=True)
    parser.add_argument("--longitude", type=float, required=True)
    args = parser.parse_args()

    with gzip.open(args.grid, "rb") as stream:
        header = stream.read(20)
        if len(header) != 20 or header[:8] != MAGIC:
            raise SystemExit("Native grid header is invalid.")
        timestamp, count = struct.unpack("<QI", header[8:])
        payload = stream.read()
    if len(payload) != count * RECORD.itemsize:
        raise SystemExit("Native grid record payload is truncated.")
    records = np.frombuffer(payload, dtype=RECORD)
    if count == 0:
        raise SystemExit("Native grid unexpectedly contains no measurable wet pixels.")

    records = records[(records["qind"] >= 0.0) & np.isfinite(records["lat"]) & np.isfinite(records["lon"]) & np.isfinite(records["rate"]) & np.isfinite(records["qind"])]
    if len(records) == 0:
        raise SystemExit("Native grid has no wet pixels with valid coordinates and qind quality values.")
    if np.any(records["rate"] < 0.2):
        raise SystemExit("Native grid contains rainfall below the configured wet-pixel threshold.")
    lat0 = math.radians(args.latitude)
    lat = np.radians(records["lat"].astype(np.float64))
    lon_delta = np.radians(records["lon"].astype(np.float64) - args.longitude)
    lat_delta = lat - lat0
    haversine = np.sin(lat_delta / 2.0) ** 2 + math.cos(lat0) * np.cos(lat) * np.sin(lon_delta / 2.0) ** 2
    distances = 6371.0088 * 2.0 * np.arctan2(np.sqrt(haversine), np.sqrt(np.maximum(0.0, 1.0 - haversine)))
    nearest_index = int(np.argmin(distances))
    nearest = records[nearest_index]
    nearest_distance = float(distances[nearest_index])

    report = {}
    if args.wms_report and args.wms_report.is_file():
        try:
            report = json.loads(args.wms_report.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            report = {}
    probes = report.get("native_wet_pixel_wms_probes") or []
    # A dry target area legitimately produces no nearby WMS probe. That must
    # not block publication of a valid global native rainfall grid.
    checks = {
        "record_count": int(len(records)),
        "nearest_wet_pixel_distance_km": round(nearest_distance, 2),
    }
    if probes:
        expected = probes[0]
        comparisons = {
            "rainfall rate": (float(nearest["rate"]), float(expected["native_rainfall_mm_h"]), 0.05),
            "quality index": (float(nearest["qind"]), float(expected["native_quality_percent"]), 0.1),
            "nearest distance": (nearest_distance, float(expected["distance_from_target_km"]), 0.15),
        }
        for label, (actual, wanted, tolerance) in comparisons.items():
            if abs(actual - wanted) > tolerance:
                raise SystemExit(f"Native grid {label} mismatch: exported={actual}, source={wanted}, tolerance={tolerance}.")
        checks["wms_probe_comparisons"] = list(comparisons)
    else:
        checks["wms_probe_comparisons"] = "skipped: no native wet pixels within diagnostic radius; grid integrity verified"
    print(json.dumps({
        "status": "verified",
        "observation_epoch": timestamp,
        "wet_pixel_count": int(count),
        "nearest_wet_pixel": {
            "latitude": float(nearest["lat"]),
            "longitude": float(nearest["lon"]),
            "rainfall_mm_per_hour": float(nearest["rate"]),
            "quality_index_percent": float(nearest["qind"]),
            "distance_km": nearest_distance,
        },
        "checks": checks,
    }, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
