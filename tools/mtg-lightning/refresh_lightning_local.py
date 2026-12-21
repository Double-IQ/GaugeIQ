#!/usr/bin/env python3
"""Acquire recent EUMETSAT MTG-LI products and atomically publish local JSON."""
from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
import zipfile
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
NATIVE = ROOT / "tools" / "mtg-lightning" / "native" / "linux-x86_64"
DECODER = NATIVE / "bin" / "decode_lightning"
COLLECTION = "EO:EUM:DAT:0691"


def run(command: list[str], *, env: dict[str, str], capture: bool = False) -> str:
    result = subprocess.run(
        command, env=env, text=True, check=False,
        stdout=subprocess.PIPE if capture else None,
        stderr=subprocess.PIPE if capture else None,
    )
    if result.returncode != 0:
        detail = (result.stderr or result.stdout or "").strip() if capture else ""
        raise RuntimeError(
            f"{Path(command[0]).name} failed with exit code {result.returncode}"
            + (f": {detail[-1200:]}" if detail else "")
        )
    return result.stdout if capture else ""


def safe_extract_archives(root: Path, destination: Path) -> int:
    extracted = 0
    destination.mkdir(parents=True, exist_ok=True)
    for archive in root.rglob("*.zip"):
        with zipfile.ZipFile(archive) as bundle:
            for member in bundle.infolist():
                if member.is_dir():
                    continue
                relative = Path(member.filename)
                if relative.is_absolute() or ".." in relative.parts:
                    raise RuntimeError(f"Unsafe path in EUMETSAT product archive: {member.filename}")
                target = (destination / relative).resolve()
                if destination.resolve() not in target.parents:
                    raise RuntimeError(f"Archive member escapes extraction directory: {member.filename}")
                target.parent.mkdir(parents=True, exist_ok=True)
                with bundle.open(member) as source, target.open("wb") as output:
                    shutil.copyfileobj(source, output, 1024 * 1024)
                extracted += 1
    return extracted


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", type=Path, required=True,
                        help="existing GaugeIQ weather-map-cache/lightning directory")
    parser.add_argument("--lookback-minutes", type=int, default=40)
    parser.add_argument("--limit", type=int, default=6)
    args = parser.parse_args()
    if not 30 <= args.lookback_minutes <= 90:
        parser.error("--lookback-minutes must be between 30 and 90")
    if not 1 <= args.limit <= 10:
        parser.error("--limit must be between 1 and 10")
    if not os.environ.get("EUMDAC_USER") or not os.environ.get("EUMDAC_PW"):
        parser.error("EUMDAC_USER and EUMDAC_PW must be provided privately in the process environment.")
    if not DECODER.is_file():
        raise RuntimeError(f"Packaged native decoder is missing: {DECODER}")

    destination = args.out.resolve()
    destination.mkdir(parents=True, exist_ok=True)
    env = os.environ.copy()
    env["LD_LIBRARY_PATH"] = str(NATIVE / "lib") + (
        ":" + env["LD_LIBRARY_PATH"] if env.get("LD_LIBRARY_PATH") else ""
    )

    now = datetime.now(timezone.utc)
    start = (now - timedelta(minutes=args.lookback_minutes)).strftime("%Y-%m-%dT%H:%M:%S")
    end = now.strftime("%Y-%m-%dT%H:%M:%S")

    with tempfile.TemporaryDirectory(prefix="gaugeiq-mtg-li-") as temporary:
        work = Path(temporary)
        products_file = work / "products.txt"
        # EUMDAC authentication and acquisition happen on this cPanel host.
        run(["eumdac", "auth"], env=env)
        search = run([
            "eumdac", "search", "-c", COLLECTION, "--start", start,
            "--end", end, "--sort", "sensing", "--desc", "--limit", str(args.limit),
        ], env=env, capture=True)
        product_ids = [line.strip() for line in search.splitlines() if line.strip()]
        if not product_ids:
            raise RuntimeError("EUMETSAT returned no recent MTG-LI products.")
        products_file.write_text("\n".join(product_ids) + "\n", encoding="utf-8")

        download_dir = work / "download"
        download_dir.mkdir()
        run([
            "eumdac", "download", "-y", "--no-progress-bars",
            "-c", COLLECTION, "-p", *product_ids, "-o", str(download_dir), "--onedir",
        ], env=env)

        netcdf_dir = work / "netcdf"
        extracted = safe_extract_archives(download_dir, netcdf_dir)
        body_files = [path for path in netcdf_dir.rglob("*.nc") if "BODY" in path.name.upper()]
        body_files.extend(
            path for path in netcdf_dir.rglob("*.nc4") if "BODY" in path.name.upper()
        )
        if not body_files:
            raise RuntimeError(
                f"No MTG-LI BODY NetCDF chunks were found in downloaded products "
                f"(archive members extracted: {extracted})."
            )

        staged_json = work / "latest.json"
        run([
            str(DECODER), "--input-dir", str(netcdf_dir), "--output", str(staged_json),
        ], env=env)
        payload = json.loads(staged_json.read_text(encoding="utf-8"))
        required = ("generated_at", "source_coverage_start", "source_coverage_end", "detections")
        if not isinstance(payload, dict) or any(key not in payload for key in required):
            raise RuntimeError("Native MTG-LI decoder returned an incomplete JSON schema.")
        if not isinstance(payload["detections"], list) or payload.get("count") != len(payload["detections"]):
            raise RuntimeError("Native MTG-LI decoder returned an inconsistent detection count.")
        coverage_end = datetime.fromisoformat(
            str(payload["source_coverage_end"]).replace("Z", "+00:00")
        )
        age_seconds = (datetime.now(timezone.utc) - coverage_end.astimezone(timezone.utc)).total_seconds()
        if age_seconds < -120 or age_seconds > 45 * 60:
            raise RuntimeError(f"MTG-LI source coverage is outside the allowed freshness window ({age_seconds:.0f}s).")

        # Validate completely before replacing the API's local cache. The live
        # endpoint continues using its previous good payload if any step fails.
        temporary_json = destination / f"latest.json.tmp.{os.getpid()}"
        shutil.copyfile(staged_json, temporary_json)
        with temporary_json.open("rb") as stream:
            os.fsync(stream.fileno())
        os.replace(temporary_json, destination / "latest.json")
        print(
            f"Published local MTG-LI coverage through {payload['source_coverage_end']}: "
            f"{payload['count']:,} flashes from {len(body_files)} BODY NetCDF chunks."
        )
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as error:
        print(f"MTG-LI local refresh failed: {type(error).__name__}: {error}", file=sys.stderr)
        raise SystemExit(1)
