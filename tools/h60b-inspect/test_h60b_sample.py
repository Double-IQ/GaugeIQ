#!/usr/bin/env python3
"""Basic structural and data-quality checks for a downloaded H-SAF H60B sample."""
from __future__ import annotations
import argparse
import gzip
import tempfile
from pathlib import Path
import numpy as np
from netCDF4 import Dataset


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path)
    args = parser.parse_args()
    if not args.file.is_file():
        parser.error(f"File not found: {args.file}")

    temp_path = None
    source = args.file
    if source.name.lower().endswith(".gz"):
        temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(temp.name)
        temp.close()
        with gzip.open(source, "rb") as inp, temp_path.open("wb") as out:
            out.write(inp.read())
        source = temp_path

    failures = []
    warnings = []
    try:
        with Dataset(str(source)) as ds:
            print("Global attributes:")
            for name in ds.ncattrs():
                print(f"  {name} = {ds.getncattr(name)}")
            print("Variables:")
            for name, var in ds.variables.items():
                print(f"  {name}: shape={var.shape}, dims={var.dimensions}, dtype={var.dtype}, units={getattr(var, 'units', None)}")

            if "rr" not in ds.variables:
                failures.append("Required rainfall variable 'rr' is absent.")
            else:
                var = ds.variables["rr"]
                if len(var.shape) < 2:
                    failures.append(f"rr should be a 2D grid or higher; got shape {var.shape}")
                units = str(getattr(var, "units", "")).strip().lower()
                if units and units not in ("mm/h", "mm hr-1", "mm h-1", "mm/hour", "mm per hour"):
                    warnings.append(f"Unexpected rr units: {units!r}; verify product documentation.")
                scale = float(getattr(var, "scale_factor", 1.0))
                offset = float(getattr(var, "add_offset", 0.0))
                if not np.isclose(scale, 0.1):
                    warnings.append(f"Expected H60B packed scale factor 0.1 based on current product notes; found {scale}.")
                ds.set_auto_maskandscale(False)
                raw = np.asarray(var[:], dtype=np.float64)
                missing = np.zeros(raw.shape, dtype=bool)
                for key in ("_FillValue", "missing_value"):
                    value = getattr(var, key, None)
                    if value is not None:
                        for item in np.asarray(value).reshape(-1):
                            missing |= raw == float(item)
                decoded = raw * scale + offset
                decoded[missing] = np.nan
                valid = decoded[np.isfinite(decoded)]
                if valid.size == 0:
                    failures.append("rr has no valid decoded cells.")
                else:
                    if np.nanmin(valid) < 0:
                        warnings.append(f"Decoded rainfall contains negative values (min={np.nanmin(valid)}).")
                    print(f"Decoded valid cells={valid.size:,}; missing={int(missing.sum()):,}; min={valid.min():.3f}; max={valid.max():.3f}; mean={valid.mean():.3f}")
                if np.any(raw == -99):
                    print("Confirmed raw -99 missing marker appears in rr.")
                else:
                    warnings.append("No raw -99 cells found; inspect the variable's declared fill/missing value instead.")
            time_candidates = [n for n in ds.variables if n.lower() in ("time", "valid_time", "observation_time")]
            if not time_candidates and not any("time" in n.lower() for n in ds.ncattrs()):
                warnings.append("Could not identify a timestamp field/attribute automatically.")
            coord_candidates = [n for n in ds.variables if n.lower() in ("lat", "latitude", "lon", "longitude", "x", "y")]
            if len(coord_candidates) < 2:
                warnings.append("Latitude/longitude or projected x/y coordinate variables not clearly identified.")
            print("\nChecks:")
            for item in warnings:
                print(f"WARNING: {item}")
            for item in failures:
                print(f"FAIL: {item}")
    finally:
        if temp_path:
            temp_path.unlink(missing_ok=True)

    if failures:
        return 1
    print("PASS: structural H60B sample checks completed (review warnings above).")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
