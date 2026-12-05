#!/usr/bin/env python3
"""Decode H-SAF H60B NetCDF rainfall-rate rr data to a CSV grid and JSON report."""
from __future__ import annotations
import argparse
import gzip
import json
from pathlib import Path
import tempfile
import numpy as np
from netCDF4 import Dataset


def open_dataset(path: Path):
    if path.name.lower().endswith(".gz"):
        temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(temp.name)
        temp.close()
        with gzip.open(path, "rb") as src, temp_path.open("wb") as dst:
            dst.write(src.read())
        ds = Dataset(str(temp_path), "r")
        ds.set_auto_maskandscale(False)
        return ds, temp_path
    ds = Dataset(str(path), "r")
    ds.set_auto_maskandscale(False)
    return ds, None


def attr(var, name, default=None):
    return getattr(var, name, default)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path, help="H60B .nc or .nc.gz input")
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test/decoded"))
    parser.add_argument("--variable", default="rr", help="rainfall variable (default: rr)")
    args = parser.parse_args()
    if not args.file.is_file():
        parser.error(f"File not found: {args.file}")
    args.out.mkdir(parents=True, exist_ok=True)

    ds, temp_path = open_dataset(args.file)
    try:
        if args.variable not in ds.variables:
            raise SystemExit(f"Variable {args.variable!r} not found. Available: {', '.join(ds.variables)}")
        var = ds.variables[args.variable]
        raw = np.asarray(var[:], dtype=np.float64)
        fill_values = []
        for key in ("_FillValue", "missing_value"):
            value = attr(var, key)
            if value is not None:
                fill_values.extend(np.asarray(value).reshape(-1).tolist())
        invalid = ~np.isfinite(raw)
        for value in fill_values:
            invalid |= raw == float(value)

        scale = float(attr(var, "scale_factor", 1.0))
        offset = float(attr(var, "add_offset", 0.0))
        decoded = raw * scale + offset
        decoded[invalid] = np.nan

        csv_path = args.out / f"{args.variable}_decoded.csv"
        np.savetxt(csv_path, decoded.reshape((-1, decoded.shape[-1])), delimiter=",", fmt="%.4f")

        report = {
            "source": str(args.file),
            "variable": args.variable,
            "dimensions": list(var.dimensions),
            "shape": list(var.shape),
            "dtype": str(var.dtype),
            "units": attr(var, "units"),
            "long_name": attr(var, "long_name"),
            "scale_factor": scale,
            "add_offset": offset,
            "raw_missing_values": fill_values,
            "missing_cell_count": int(invalid.sum()),
            "decoded_valid_min": float(np.nanmin(decoded)) if np.isfinite(decoded).any() else None,
            "decoded_valid_max": float(np.nanmax(decoded)) if np.isfinite(decoded).any() else None,
            "decoded_valid_mean": float(np.nanmean(decoded)) if np.isfinite(decoded).any() else None,
            "global_attributes": {k: str(ds.getncattr(k)) for k in ds.ncattrs()},
            "variables": {name: {"dimensions": list(v.dimensions), "shape": list(v.shape), "dtype": str(v.dtype),
                                 "units": attr(v, "units"), "standard_name": attr(v, "standard_name")}
                         for name, v in ds.variables.items()},
            "coordinate_variables": [name for name in ds.variables if name.lower() in ("lat", "latitude", "lon", "longitude", "x", "y")],
            "note": "Coordinates/projection are reported as stored; no projection or geolocation is guessed."
        }
        json_path = args.out / f"{args.variable}_metadata.json"
        json_path.write_text(json.dumps(report, indent=2, default=str) + "\n", encoding="utf-8")
        print(json.dumps(report, indent=2, default=str))
        print(f"CSV grid: {csv_path}")
        print(f"Metadata: {json_path}")
    finally:
        ds.close()
        if temp_path:
            temp_path.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
