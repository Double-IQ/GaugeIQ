#!/usr/bin/env python3
"""Export a compact, geolocated H60B native-rain grid for GaugeIQ production use."""
from __future__ import annotations
import argparse
import gzip
import json
import re
import struct
import shutil
from pathlib import Path

import numpy as np
from netCDF4 import Dataset
from pyproj import CRS, Transformer

MAGIC = b"GIQH60B1"
RECORD = np.dtype([("lat", "<f4"), ("lon", "<f4"), ("rate", "<f4"), ("qind", "<f4")])


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path)
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test/native"))
    parser.add_argument("--threshold", type=float, default=0.2)
    args = parser.parse_args()
    if not args.file.is_file():
        parser.error(f"File not found: {args.file}")
    match = re.search(r"_(\d{8})_(\d{4})_", args.file.name)
    if not match:
        raise SystemExit("Cannot determine the UTC observation time from the H60B filename.")
    from datetime import datetime, timezone
    observed = datetime.strptime("".join(match.groups()), "%Y%m%d%H%M").replace(tzinfo=timezone.utc)
    epoch = int(observed.timestamp())

    args.out.mkdir(parents=True, exist_ok=True)
    temporary = args.file
    decompressed = None
    if args.file.name.lower().endswith(".gz"):
        import tempfile
        handle = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        decompressed = Path(handle.name)
        handle.close()
        with gzip.open(args.file, "rb") as source, decompressed.open("wb") as target:
            while chunk := source.read(1024 * 1024):
                target.write(chunk)
        temporary = decompressed

    try:
        with Dataset(str(temporary), "r") as ds:
            # Decode the file's scale_factor exactly once below; netCDF4's
            # automatic mask/scale must remain disabled for raw source values.
            ds.set_auto_maskandscale(False)
            rr_var = ds.variables["rr"]
            rr_raw = np.asarray(rr_var[:], dtype=np.float32)
            rr = rr_raw * np.float32(getattr(rr_var, "scale_factor", 1.0)) + np.float32(getattr(rr_var, "add_offset", 0.0))
            invalid = ~np.isfinite(rr_raw)
            for key in ("_FillValue", "missing_value"):
                value = getattr(rr_var, key, None)
                if value is not None:
                    invalid |= np.isin(rr_raw, np.asarray(value))
            rr[invalid] = np.nan

            qvar = ds.variables.get("qind")
            if qvar is None:
                raise ValueError("Native H60B sample has no qind quality-index variable.")
            qraw = np.asarray(qvar[:], dtype=np.float32)
            qinvalid = ~np.isfinite(qraw)
            for key in ("_FillValue", "missing_value"):
                value = getattr(qvar, key, None)
                if value is not None:
                    qinvalid |= np.isin(qraw, np.asarray(value))
            qraw[qinvalid] = np.nan
            if qraw.shape != rr.shape:
                raise ValueError("H60B qind grid shape does not match rr.")

            nx = np.asarray(ds.variables["nx"][:], dtype=np.float64)
            ny = np.asarray(ds.variables["ny"][:], dtype=np.float64)
            height = float(getattr(ds, "satellite_altitude", 35785831.0))
            projection = str(getattr(ds, "gdal_projection", ""))
            if not projection:
                raise ValueError("H60B sample is missing geostationary projection metadata.")
            geos = CRS.from_proj4(projection + " +units=m +no_defs")
            transformer = Transformer.from_crs(geos, CRS.from_epsg(4326), always_xy=True)

            rows, cols = np.where(np.isfinite(rr) & (rr >= args.threshold) & np.isfinite(qraw) & (qraw >= 0.0))
            if rows.size == 0:
                records = np.empty(0, dtype=RECORD)
            else:
                x = nx[cols] * height
                y = ny[rows] * height
                lon, lat = transformer.transform(x, y)
                lon = np.asarray(lon, dtype=np.float64)
                lat = np.asarray(lat, dtype=np.float64)
                valid = np.isfinite(lat) & np.isfinite(lon) & (lat >= -90) & (lat <= 90) & (lon >= -180) & (lon <= 180)
                records = np.empty(int(valid.sum()), dtype=RECORD)
                records["lat"] = lat[valid].astype(np.float32)
                records["lon"] = lon[valid].astype(np.float32)
                records["rate"] = rr[rows[valid], cols[valid]].astype(np.float32)
                records["qind"] = np.where(
                    np.isfinite(qraw[rows[valid], cols[valid]]),
                    qraw[rows[valid], cols[valid]],
                    -1.0
                ).astype(np.float32)

            observation_name = observed.strftime("%Y%m%dT%H%MZ") + ".h60b.gz"
            observation_path = args.out / observation_name
            raw_path = args.out / "latest.h60b"
            gz_path = args.out / "latest.h60b.gz"
            with raw_path.open("wb") as output:
                output.write(MAGIC)
                output.write(struct.pack("<QI", epoch, len(records)))
                output.write(records.tobytes(order="C"))
            with raw_path.open("rb") as source, observation_path.open("wb") as raw_gz:
                with gzip.GzipFile(fileobj=raw_gz, mode="wb", compresslevel=6, mtime=0) as compressed:
                    while chunk := source.read(1024 * 1024):
                        compressed.write(chunk)
            raw_path.unlink(missing_ok=True)
            shutil.copyfile(observation_path, gz_path)

            metadata = {
                "source": "H-SAF H60B native NetCDF",
                "observation_time": observed.isoformat().replace("+00:00", "Z"),
                "source_file": args.file.name,
                "threshold_mm_per_hour": args.threshold,
                "wet_pixel_count": int(len(records)),
                "record_bytes": int(RECORD.itemsize),
                "quality_variable": "qind",
                "rainfall_variable": "rr",
                "rainfall_units": "mm/h",
                "quality_units": "%",
                "quality_filter": "qind >= 0; missing qind pixels excluded",
                "binary_file": gz_path.name,
                "observation_binary_file": observation_path.name,
                "binary_format": "GIQH60B1 | uint64_le unix_timestamp | uint32_le count | repeated float32_le latitude, longitude, rr_mm_h, qind_percent",
                "acknowledgement": "H-SAF operated by EUMETSAT (Darmstadt, Germany); H-SAF data used under CC-BY-4.0.",
            }
            (args.out / "latest.json").write_text(json.dumps(metadata, indent=2) + "\n", encoding="utf-8")
            print(json.dumps(metadata, indent=2))
    finally:
        if decompressed:
            decompressed.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
