#!/usr/bin/env python3
"""Decode H-SAF H60B rainfall and geolocate optional point samples."""
from __future__ import annotations
import argparse
import gzip
import json
from pathlib import Path
import tempfile

import numpy as np
from netCDF4 import Dataset
from pyproj import CRS, Transformer


def open_dataset(path: Path):
    if path.name.lower().endswith(".gz"):
        temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
        temp_path = Path(temp.name)
        temp.close()
        with gzip.open(path, "rb") as src, temp_path.open("wb") as dst:
            dst.write(src.read())
        ds = Dataset(str(temp_path), "r")
    else:
        ds, temp_path = Dataset(str(path), "r"), None
    ds.set_auto_maskandscale(False)
    return ds, temp_path


def attr(obj, name, default=None):
    return getattr(obj, name, default)


def missing_mask(raw: np.ndarray, var) -> tuple[np.ndarray, list[float]]:
    values = []
    for key in ("_FillValue", "missing_value"):
        value = attr(var, key)
        if value is not None:
            values.extend(float(v) for v in np.asarray(value).reshape(-1))
    invalid = ~np.isfinite(raw)
    for value in values:
        invalid |= raw == value
    return invalid, values


def geolocate(ds, lat: float, lon: float) -> dict:
    """Map lon/lat to the nearest H60B SEVIRI scan pixel using file metadata."""
    if "nx" not in ds.variables or "ny" not in ds.variables:
        raise ValueError("H60B geolocation requires nx and ny scan-coordinate variables")
    projection = attr(ds, "gdal_projection")
    if not projection:
        raise ValueError("H60B file does not contain gdal_projection metadata")

    nx = np.asarray(ds.variables["nx"][:], dtype=np.float64)
    ny = np.asarray(ds.variables["ny"][:], dtype=np.float64)
    height = float(attr(ds, "satellite_altitude", 35785831.0))
    if str(attr(ds.variables["nx"], "units", "")).lower() != "radian":
        raise ValueError("Expected nx scan coordinates in radians")
    if str(attr(ds.variables["ny"], "units", "")).lower() != "radian":
        raise ValueError("Expected ny scan coordinates in radians")

    # H60B nx/ny are scan angles; PROJ geos expects projected metres.
    x_m, y_m = nx * height, ny * height
    geos = CRS.from_proj4(projection + " +units=m +no_defs")
    transformer = Transformer.from_crs(CRS.from_epsg(4326), geos, always_xy=True)
    target_x, target_y = transformer.transform(lon, lat)
    x_step = float(np.nanmedian(np.abs(np.diff(x_m))))
    y_step = float(np.nanmedian(np.abs(np.diff(y_m))))
    if (target_x < np.nanmin(x_m) - x_step / 2 or target_x > np.nanmax(x_m) + x_step / 2
            or target_y < np.nanmin(y_m) - y_step / 2 or target_y > np.nanmax(y_m) + y_step / 2):
        raise ValueError(f"Point ({lat}, {lon}) is outside the H60B scan grid")
    col = int(np.nanargmin(np.abs(x_m - target_x)))
    row = int(np.nanargmin(np.abs(y_m - target_y)))
    return {
        "latitude": lat, "longitude": lon, "row": row, "column": col,
        "projected_x_m": float(target_x), "projected_y_m": float(target_y),
        "pixel_center_x_m": float(x_m[col]), "pixel_center_y_m": float(y_m[row]),
        "x_scan_step_m": x_step, "y_scan_step_m": y_step,
        "center_offset_x_m": float(x_m[col] - target_x),
        "center_offset_y_m": float(y_m[row] - target_y),
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path, help="H60B .nc or .nc.gz input")
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test/decoded"))
    parser.add_argument("--variable", default="rr", help="rainfall variable (default: rr)")
    parser.add_argument("--point-lat", type=float, action="append", default=[],
                        help="Latitude to sample; may be supplied with --point-lon")
    parser.add_argument("--point-lon", type=float, action="append", default=[],
                        help="Longitude to sample; may be supplied with --point-lat")
    args = parser.parse_args()
    if not args.file.is_file():
        parser.error(f"File not found: {args.file}")
    if len(args.point_lat) != len(args.point_lon):
        parser.error("Supply matching numbers of --point-lat and --point-lon")
    args.out.mkdir(parents=True, exist_ok=True)

    ds, temp_path = open_dataset(args.file)
    try:
        if args.variable not in ds.variables:
            raise SystemExit(f"Variable {args.variable!r} not found. Available: {', '.join(ds.variables)}")
        var = ds.variables[args.variable]
        raw = np.asarray(var[:], dtype=np.float64)
        invalid, fill_values = missing_mask(raw, var)
        scale = float(attr(var, "scale_factor", 1.0))
        offset = float(attr(var, "add_offset", 0.0))
        decoded = raw * scale + offset
        decoded[invalid] = np.nan
        valid = decoded[np.isfinite(decoded)]

        quality_report = None
        quality_grid = None
        quality_csv = None
        if "qind" in ds.variables:
            qvar = ds.variables["qind"]
            qraw = np.asarray(qvar[:], dtype=np.float64)
            qinvalid, qfills = missing_mask(qraw, qvar)
            qvalid = qraw[~qinvalid]
            quality_grid = qraw.copy()
            quality_grid[qinvalid] = np.nan
            if qraw.shape != raw.shape:
                raise ValueError(f"qind shape {qraw.shape} does not match rr shape {raw.shape}")
            quality_csv = args.out / "qind_decoded.csv"
            np.savetxt(quality_csv, quality_grid.reshape((-1, quality_grid.shape[-1])),
                       delimiter=",", fmt="%.1f")
            quality_report = {
                "variable": "qind", "long_name": attr(qvar, "long_name"),
                "units": attr(qvar, "units"), "shape": list(qvar.shape),
                "raw_missing_values": qfills, "missing_cell_count": int(qinvalid.sum()),
                "valid_cell_count": int(qvalid.size),
                "valid_min": float(qvalid.min()) if qvalid.size else None,
                "valid_max": float(qvalid.max()) if qvalid.size else None,
                "valid_mean": float(qvalid.mean()) if qvalid.size else None,
                "out_of_range_count": int(((qvalid < 0) | (qvalid > 100)).sum()),
                "csv_grid": str(quality_csv),
            }

        csv_path = args.out / f"{args.variable}_decoded.csv"
        np.savetxt(csv_path, decoded.reshape((-1, decoded.shape[-1])), delimiter=",", fmt="%.4f")

        point_results = []
        for lat, lon in zip(args.point_lat, args.point_lon):
            point = geolocate(ds, lat, lon)
            row, col = point["row"], point["column"]
            point["rainfall_mm_h"] = float(decoded[row, col]) if np.isfinite(decoded[row, col]) else None
            if quality_grid is not None:
                point["quality_index_percent"] = float(quality_grid[row, col]) if np.isfinite(quality_grid[row, col]) else None
            point_results.append(point)

        report = {
            "source": str(args.file), "variable": args.variable,
            "dimensions": list(var.dimensions), "shape": list(var.shape),
            "dtype": str(var.dtype), "units": attr(var, "units"),
            "long_name": attr(var, "long_name"), "scale_factor": scale,
            "add_offset": offset, "raw_missing_values": fill_values,
            "missing_cell_count": int(invalid.sum()), "valid_cell_count": int(valid.size),
            "decoded_valid_min": float(valid.min()) if valid.size else None,
            "decoded_valid_max": float(valid.max()) if valid.size else None,
            "decoded_valid_mean": float(valid.mean()) if valid.size else None,
            "rainfall_csv_grid": str(csv_path), "quality": quality_report,
            "geostationary_projection": attr(ds, "gdal_projection"),
            "scan_coordinate_variables": {
                name: {"shape": list(ds.variables[name].shape), "units": attr(ds.variables[name], "units")}
                for name in ("nx", "ny") if name in ds.variables
            },
            "geolocated_points": point_results,
            "global_attributes": {k: str(ds.getncattr(k)) for k in ds.ncattrs()},
            "variables": {name: {"dimensions": list(v.dimensions), "shape": list(v.shape),
                                 "dtype": str(v.dtype), "units": attr(v, "units"),
                                 "standard_name": attr(v, "standard_name")}
                          for name, v in ds.variables.items()},
            "note": "nx/ny scan angles are converted to metres using satellite_altitude and transformed with the file's geostationary projection.",
        }
        json_path = args.out / f"{args.variable}_metadata.json"
        json_path.write_text(json.dumps(report, indent=2, default=str) + "\n", encoding="utf-8")
        print(json.dumps(report, indent=2, default=str))
        print(f"Rainfall CSV grid: {csv_path}")
        if quality_csv:
            print(f"Quality CSV grid: {quality_csv}")
        print(f"Metadata: {json_path}")
    finally:
        ds.close()
        if temp_path:
            temp_path.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
