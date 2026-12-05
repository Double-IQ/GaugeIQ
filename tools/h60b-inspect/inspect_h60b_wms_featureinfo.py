#!/usr/bin/env python3
"""Check whether EUMETSAT exposes numeric H60B pixels through WMS GetFeatureInfo.

This is a read-only integration probe. It does not change GaugeIQ's live radar.
"""
from __future__ import annotations

import argparse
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
    observation_time = sorted(time_values)[-1] if time_values else None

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
        result = {
            "source": "EUMETSAT WMS", "layer": LAYER, "queryable": True,
            "capabilities_content_type": caps_type, "get_feature_info_formats": request_formats,
            "observation_time": observation_time, "latitude": args.latitude,
            "longitude": args.longitude, "radius_km": args.radius_km,
            "request_content_type": content_type, "response_bytes": len(body),
            "response_excerpt": text_body[:3000], "is_exception_document": looks_like_exception,
            "result": "response_received" if text_body and not looks_like_exception else "no_numeric_response_confirmed",
            "note": "A returned band/value must be interpreted and validated before production use."
        }
    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
    print(json.dumps(result, indent=2))
    return 0 if result.get("result") in ("response_received", "not_queryable") else 2


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        print(f"H60B WMS probe failed: {exc}", file=sys.stderr)
        raise
