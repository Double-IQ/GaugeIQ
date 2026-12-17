#!/usr/bin/env python3
"""Check whether EUMETSAT exposes numeric H60B pixels through WMS GetFeatureInfo.

This is a read-only integration probe. It does not change GaugeIQ's live radar.
"""
from __future__ import annotations

import argparse
import gzip
import json
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from math import log, tan, pi
from pathlib import Path

import numpy as np
from netCDF4 import Dataset
from pyproj import CRS, Transformer, Geod

BASE = "https://view.eumetsat.int/geoserver/ows"
LAYER = "msg_fes:h60b"
USER_AGENT = "GaugeIQ-H60B-WMS-Inspector/1.0"


def request(params: dict[str, str], timeout: int = 45) -> tuple[bytes, str]:
    url = BASE + "?" + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "*/*"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as response:
            return response.read(), response.headers.get("Content-Type", "")
    except urllib.error.HTTPError as exc:
        body = exc.read(4000).decode("utf-8", "replace")
        raise RuntimeError(f"EUMETSAT returned HTTP {exc.code}: {body[:1000]}") from exc


def child_text(node: ET.Element, local_name: str) -> str | None:
    for child in node.iter():
        if child.tag.rsplit("}", 1)[-1] == local_name and child.text:
            return child.text.strip()
    return None


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--latitude", type=float, default=-32.9870)
    parser.add_argument("--longitude", type=float, default=27.9325)
    parser.add_argument("--radius-km", type=float, default=25.0)
    parser.add_argument("--netcdf", type=Path, default=None, help="H60B NetCDF or .nc.gz file for native wet-pixel comparison")
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test/wms-feature-info.json"))
    args = parser.parse_args()

    caps, caps_type = request({"service": "WMS", "version": "1.3.0", "request": "GetCapabilities"})
    root = ET.fromstring(caps)
    target = None
    for node in root.iter():
        if node.tag.rsplit("}", 1)[-1] == "Layer" and child_text(node, "Name") == LAYER:
            target = node
            break
    if target is None:
        raise RuntimeError(f"Layer {LAYER} was not present in GetCapabilities.")

    queryable = target.attrib.get("queryable", "0") == "1"
    time_values = []
    for node in target.iter():
        if node.tag.rsplit("}", 1)[-1] in ("Dimension", "Extent") and node.attrib.get("name", "").lower() == "time":
            if node.text:
                time_values.extend(re.findall(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z", node.text))
    latest_advertised_time = sorted(time_values)[-1] if time_values else None
    # NetCDF filename carries its actual observation slot, e.g. _20261217_1300_.
    sample_time = None
    if args.netcdf:
        match = re.search(r"_(\d{8})_(\d{4})_", args.netcdf.name)
        if match:
            sample_time = datetime.strptime(match.group(1) + match.group(2), "%Y%m%d%H%M").replace(tzinfo=timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.000Z")
    observation_time = sample_time or latest_advertised_time

    request_formats = []
    for node in root.iter():
        if node.tag.rsplit("}", 1)[-1] == "GetFeatureInfo":
            request_formats = [c.text.strip() for c in node.iter()
                               if c.tag.rsplit("}", 1)[-1] == "Format" and c.text]
            break

    if not queryable:
        result = {
            "source": "EUMETSAT WMS", "layer": LAYER, "queryable": False,
            "capabilities_content_type": caps_type, "get_feature_info_formats": request_formats,
            "latest_advertised_observation": observation_time,
            "result": "not_queryable",
            "note": "The H60B WMS layer is not marked queryable; do not use WMS GetFeatureInfo as a numeric rainfall feed."
        }
    else:
        # WMS 1.3.0 / EPSG:3857 uses x,y order. A 25 km square is rendered
        # into a 101x101 context; the centre pixel is the requested location.
        radius_m = args.radius_km * 1000.0
        earth = 6378137.0
        x = earth * args.longitude * pi / 180.0
        y = earth * log(tan(pi / 4.0 + args.latitude * pi / 360.0))
        bbox = [x-radius_m, y-radius_m, x+radius_m, y+radius_m]
        params = {
            "service": "WMS", "version": "1.3.0", "request": "GetFeatureInfo",
            "layers": LAYER, "query_layers": LAYER, "styles": "",
            "crs": "EPSG:3857",
            "bbox": ",".join(f"{v:.3f}" for v in bbox),
            "width": "101", "height": "101", "i": "50", "j": "50",
            "feature_count": "1", "buffer": "4", "info_format": "text/plain",
        }
        if observation_time:
            params["time"] = observation_time
        body, content_type = request(params)
        text_body = body.decode("utf-8", "replace").strip()
        looks_like_exception = ("ServiceException" in text_body or "ExceptionReport" in text_body
                                or text_body.lstrip().startswith("<"))
        # GetFeatureInfo exposes the rendered RGB style, not native rr/qind.
        # A successful HTTP response is not proof of numeric rainfall access.
        rgb_values = {
            key: float(value)
            for key, value in re.findall(r"^(RED|GREEN|BLUE)_BAND\s*=\s*([-+0-9.eE]+)\s*$",
                                         text_body, flags=re.MULTILINE)
        }
        rendered_rgb_only = set(rgb_values) == {"RED", "GREEN", "BLUE"}
        result = {
            "source": "EUMETSAT WMS", "layer": LAYER, "queryable": True,
            "capabilities_content_type": caps_type, "get_feature_info_formats": request_formats,
            "observation_time": observation_time, "latest_advertised_observation": latest_advertised_time, "native_sample_observation": sample_time, "latitude": args.latitude,
            "longitude": args.longitude, "radius_km": args.radius_km,
            "request_content_type": content_type, "response_bytes": len(body),
            "response_excerpt": text_body[:3000], "is_exception_document": looks_like_exception,
            "rendered_rgb": rgb_values if rendered_rgb_only else None,
            "numeric_rainfall_available": False,
            "result": ("rendered_rgb_only_not_numeric" if rendered_rgb_only else
                       "response_received_unclassified" if text_body and not looks_like_exception else
                       "no_numeric_response_confirmed"),
            "note": "GetFeatureInfo returned rendered RGB style bands, not native rr (mm/h) or qind (%). Do not use these RGB values as rainfall measurements."
        }

        # Compare WMS output at actual native wet pixels from the same observation.
        if args.netcdf:
            import tempfile
            source = args.netcdf
            temp_path = None
            if source.name.lower().endswith(".gz"):
                temp = tempfile.NamedTemporaryFile(suffix=".nc", delete=False)
                temp_path = Path(temp.name)
                temp.close()
                with gzip.open(source, "rb") as src, temp_path.open("wb") as dst:
                    dst.write(src.read())
                source = temp_path
            try:
                with Dataset(str(source), "r") as ds:
                    ds.set_auto_maskandscale(False)
                    rr_var = ds.variables["rr"]
                    rr = np.asarray(rr_var[:], dtype=np.float64)
                    rr = rr * float(getattr(rr_var, "scale_factor", 1.0)) + float(getattr(rr_var, "add_offset", 0.0))
                    q = np.asarray(ds.variables["qind"][:], dtype=np.float64)
                    rr[rr < 0] = np.nan
                    q[q < 0] = np.nan
                    height = float(getattr(ds, "satellite_altitude", 35785831.0))
                    nx = np.asarray(ds.variables["nx"][:], dtype=np.float64) * height
                    ny = np.asarray(ds.variables["ny"][:], dtype=np.float64) * height
                    projection = CRS.from_proj4(str(getattr(ds, "gdal_projection")) + " +units=m +no_defs")
                    forward = Transformer.from_crs(CRS.from_epsg(4326), projection, always_xy=True)
                    inverse = Transformer.from_crs(projection, CRS.from_epsg(4326), always_xy=True)
                    tx, ty = forward.transform(args.longitude, args.latitude)
                    col0, row0 = int(np.argmin(abs(nx-tx))), int(np.argmin(abs(ny-ty)))
                    rows, cols = np.where(np.isfinite(rr) & (rr >= 0.2) & np.isfinite(q) & (q >= 0))
                    if len(rows):
                        lons, lats = inverse.transform(nx[cols], ny[rows])
                        _, _, distances = Geod(ellps="WGS84").inv(
                            np.full(len(rows), args.longitude), np.full(len(rows), args.latitude), lons, lats)
                        candidates = np.where(distances <= args.radius_km * 1000)[0]
                        candidates = sorted(candidates, key=lambda k: distances[k])[:5]
                    else:
                        candidates = []
                    probes = []
                    for index in candidates:
                        lat, lon = float(lats[index]), float(lons[index])
                        px, py = forward.transform(lon, lat)
                        radius = radius_m  # Match the target query scale; avoid zoom-dependent WMS sampling
                        bbox = [px-radius, py-radius, px+radius, py+radius]
                        query = {
                            "service": "WMS", "version": "1.3.0", "request": "GetFeatureInfo",
                            "layers": LAYER, "query_layers": LAYER, "styles": "", "crs": "EPSG:3857",
                            "bbox": ",".join(f"{v:.3f}" for v in bbox),
                            "width": "101", "height": "101", "i": "50", "j": "50",
                            "feature_count": "1", "buffer": "4", "info_format": "text/plain",
                        }
                        if observation_time:
                            query["time"] = observation_time
                        wet_body, wet_type = request(query)
                        probes.append({
                            "latitude": lat, "longitude": lon,
                            "distance_from_target_km": round(float(distances[index])/1000, 2),
                            "native_rainfall_mm_h": float(rr[rows[index], cols[index]]),
                            "native_quality_percent": float(q[rows[index], cols[index]]),
                            "wms_content_type": wet_type,
                            "wms_response": wet_body.decode("utf-8", "replace").strip()[:1200],
                        })
                    for probe in probes:
                        probe_rgb = {
                            key: float(value)
                            for key, value in re.findall(r"^(RED|GREEN|BLUE)_BAND\s*=\s*([-+0-9.eE]+)\s*$",
                                                         probe["wms_response"], flags=re.MULTILINE)
                        }
                        probe["rendered_rgb"] = probe_rgb if set(probe_rgb) == {"RED", "GREEN", "BLUE"} else None
                        probe["numeric_rainfall_available"] = False
                    result["native_wet_pixel_wms_probes"] = probes
                    result["native_target_pixel"] = {
                        "row": row0, "column": col0,
                        "rainfall_mm_h": float(rr[row0, col0]),
                        "quality_percent": float(q[row0, col0]),
                    }
            finally:
                if temp_path:
                    temp_path.unlink(missing_ok=True)
            result["note"] = "Native rr/qind values are authoritative for numeric rainfall. This WMS GetFeatureInfo endpoint returns rendered RGB style values, not numeric rainfall; use it only as a visual-layer diagnostic. WMS timestamp publication may also lag the native sample."
    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
    print(json.dumps(result, indent=2))
    return 0 if result.get("result") in ("rendered_rgb_only_not_numeric", "response_received_unclassified", "response_received", "not_queryable") else 2


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        print(f"H60B WMS probe failed: {exc}", file=sys.stderr)
        raise
