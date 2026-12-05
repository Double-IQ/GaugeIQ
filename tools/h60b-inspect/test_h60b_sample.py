#!/usr/bin/env python3
"""Structural and data-quality checks for an H-SAF H60B NetCDF sample."""
from __future__ import annotations
import argparse
import gzip
import tempfile
from pathlib import Path

import numpy as np
from netCDF4 import Dataset


def raw_values(ds, name):
    var = ds.variables[name]
    ds.set_auto_maskandscale(False)
    raw = np.asarray(var[:], dtype=np.float64)
    missing = np.zeros(raw.shape, dtype=bool)
    markers = []
    for key in ("_FillValue", "missing_value"):
        value = getattr(var, key, None)
        if value is not None:
            for item in np.asarray(value).reshape(-1):
                markers.append(float(item))
                missing |= raw == float(item)
    return var, raw, missing, markers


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

    failures, warnings = [], []
    try:
        with Dataset(str(source)) as ds:
            print("H60B global attributes:")
            for name in ds.ncattrs():
                print(f"  {name} = {ds.getncattr(name)}")
            print("Variables:")
            for name, var in ds.variables.items():
                print(f"  {name}: shape={var.shape}, dims={var.dimensions}, dtype={var.dtype}, units={getattr(var, 'units', None)}")

            if "rr" not in ds.variables:
                failures.append("Required rainfall variable 'rr' is absent.")
            else:
                var, raw, missing, markers = raw_values(ds, "rr")
                if raw.ndim != 2:
                    failures.append(f"rr must be a 2D grid; got shape {raw.shape}")
                if raw.shape != (3712, 3712):
                    warnings.append(f"Expected current H60B grid 3712x3712; got {raw.shape}.")
                units = str(getattr(var, "units", "")).strip().lower()
                if units not in ("mm/h", "mm hr-1", "mm h-1", "mm/hour", "mm per hour"):
                    failures.append(f"Unexpected or missing rr units: {units!r}.")
                scale = float(getattr(var, "scale_factor", 1.0))
                if not np.isclose(scale, 0.1):
                    warnings.append(f"Expected packed scale factor 0.1; found {scale}.")
                decoded = raw * scale + float(getattr(var, "add_offset", 0.0))
                decoded[missing] = np.nan
                valid = decoded[np.isfinite(decoded)]
                if not valid.size:
                    failures.append("rr has no valid decoded cells.")
                else:
                    if valid.min() < 0:
                        warnings.append(f"Decoded rainfall contains negative values (min={valid.min()}).")
                    print(f"rr: valid={valid.size:,}; missing={int(missing.sum()):,}; fill markers={markers}; min={valid.min():.3f}; max={valid.max():.3f}; mean={valid.mean():.3f} mm/h")

            if "qind" not in ds.variables:
                failures.append("Required pixel quality variable 'qind' is absent.")
            else:
                qvar, qraw, qmissing, qmarkers = raw_values(ds, "qind")
                qvalid = qraw[~qmissing]
                if "rr" in ds.variables and qraw.shape != ds.variables["rr"].shape:
                    failures.append(f"qind shape {qraw.shape} does not match rr shape {ds.variables['rr'].shape}.")
                if not qvalid.size:
                    failures.append("qind has no valid quality-index cells.")
                else:
                    out_of_range = int(((qvalid < 0) | (qvalid > 100)).sum())
                    if out_of_range:
                        failures.append(f"qind contains {out_of_range} values outside 0..100 percent.")
                    print(f"qind: valid={qvalid.size:,}; missing={int(qmissing.sum()):,}; fill markers={qmarkers}; min={qvalid.min():.0f}; max={qvalid.max():.0f}; mean={qvalid.mean():.2f}%")

            for name in ("nx", "ny"):
                if name not in ds.variables:
                    failures.append(f"Required scan-coordinate variable {name!r} is absent.")
                elif ds.variables[name].ndim != 1 or str(getattr(ds.variables[name], "units", "")).lower() != "radian":
                    failures.append(f"{name} must be a one-dimensional radian scan-coordinate array.")
            if "rr" in ds.variables:
                if "nx" in ds.variables and len(ds.variables["nx"]) != ds.variables["rr"].shape[1]:
                    failures.append("nx length does not match rr columns.")
                if "ny" in ds.variables and len(ds.variables["ny"]) != ds.variables["rr"].shape[0]:
                    failures.append("ny length does not match rr rows.")
            projection = str(getattr(ds, "gdal_projection", ""))
            if "+proj=geos" not in projection or "+sweep=y" not in projection:
                failures.append("Expected geostationary gdal_projection with sweep=y is missing.")
            if "satellite_altitude" not in ds.ncattrs():
                failures.append("satellite_altitude metadata is missing.")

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
    print("PASS: H60B rainfall, quality and geostationary grid checks completed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
