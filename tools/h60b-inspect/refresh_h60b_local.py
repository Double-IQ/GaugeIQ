#!/usr/bin/env python3
"""Acquire, decode, validate and atomically publish one local H60B observation."""
from __future__ import annotations

import argparse
import gzip
import json
import os
import shutil
import struct
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
FETCH = ROOT / "tools" / "h60b-inspect" / "fetch_h60b_sample.py"
EXPORT = ROOT / "tools" / "h60b-inspect" / "export_h60b_native_grid.py"
MAGIC = b"GIQH60B1"


def atomic_copy(source: Path, target: Path) -> None:
    target.parent.mkdir(parents=True, exist_ok=True)
    temporary = target.with_name(target.name + f".tmp.{os.getpid()}")
    try:
        with source.open("rb") as src, temporary.open("wb") as dst:
            shutil.copyfileobj(src, dst, 1024 * 1024)
            dst.flush()
            os.fsync(dst.fileno())
        os.replace(temporary, target)
    finally:
        temporary.unlink(missing_ok=True)


def validate_grid(path: Path, expected_epoch: int) -> int:
    if not path.is_file() or path.stat().st_size <= 20:
        raise RuntimeError("Decoded H60B grid is missing or unexpectedly small.")
    with gzip.open(path, "rb") as stream:
        header = stream.read(20)
    if len(header) != 20 or header[:8] != MAGIC:
        raise RuntimeError("Decoded H60B grid has an invalid GIQH60B1 header.")
    timestamp, count = struct.unpack("<QI", header[8:])
    if timestamp != expected_epoch:
        raise RuntimeError("Decoded H60B grid timestamp does not match its source filename.")
    expected_size = 20 + count * 16
    with gzip.open(path, "rb") as stream:
        stream.seek(0, os.SEEK_END)
        actual_size = stream.tell()
    if actual_size != expected_size:
        raise RuntimeError("Decoded H60B grid record count does not match its payload size.")
    return count


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", type=Path, required=True,
                        help="existing GaugeIQ EUMETSAT native observation cache directory")
    parser.add_argument("--threshold", type=float, default=0.2)
    parser.add_argument("--keep", type=int, default=20)
    parser.add_argument("--host", default="ftphsaf.meteoam.it")
    args = parser.parse_args()
    if not 0.2 <= args.threshold <= 100:
        parser.error("--threshold must be between 0.2 and 100 mm/h")
    if not 4 <= args.keep <= 64:
        parser.error("--keep must be between 4 and 64 observations")
    if not os.environ.get("HSAF_FTP_USER") or not os.environ.get("HSAF_FTP_PASSWORD"):
        parser.error("HSAF_FTP_USER and HSAF_FTP_PASSWORD must be provided privately in the process environment.")

    destination = args.out.resolve()
    destination.mkdir(parents=True, exist_ok=True)
    latest_metadata = destination / "latest.json"
    known_source = ""
    if latest_metadata.is_file():
        try:
            previous = json.loads(latest_metadata.read_text(encoding="utf-8"))
            previous_source = str(previous.get("source_file", ""))
            previous_filename = str(previous.get("observation_binary_file", ""))
            previous_time = datetime.fromisoformat(
                str(previous.get("observation_time", "")).replace("Z", "+00:00")
            )
            previous_path = destination / previous_filename
            if (
                previous_source
                and previous_filename
                and Path(previous_filename).name == previous_filename
                and previous_time.tzinfo is not None
                and previous_path.is_file()
                and validate_grid(
                    previous_path,
                    int(previous_time.astimezone(timezone.utc).timestamp()),
                ) >= 0
            ):
                known_source = previous_source
        except (OSError, ValueError, KeyError, TypeError, json.JSONDecodeError, RuntimeError):
            # If the last local archive is absent or corrupt, force a fresh
            # download even when the FTP listing itself has not advanced.
            known_source = ""

    with tempfile.TemporaryDirectory(prefix="gaugeiq-h60b-") as temporary:
        work = Path(temporary)
        downloads = work / "downloads"
        native = work / "native"
        fetch_command = [
            sys.executable, str(FETCH), "--out", str(downloads),
            "--count", "1", "--host", args.host,
        ]
        if known_source:
            fetch_command.extend(["--known-source", known_source])
        fetched = subprocess.run(fetch_command, check=False, env=os.environ.copy())
        if fetched.returncode != 0:
            raise RuntimeError(f"H-SAF acquisition failed with exit code {fetched.returncode}.")
        samples = sorted(downloads.glob("*.nc.gz"))
        if not samples:
            print("H60B is unchanged; the previously published local observation is retained.")
            return 0

        sample = samples[-1]
        subprocess.run([
            sys.executable, str(EXPORT), str(sample),
            "--out", str(native), "--threshold", str(args.threshold),
        ], check=True, env=os.environ.copy())

        metadata = json.loads((native / "latest.json").read_text(encoding="utf-8"))
        filename = str(metadata.get("observation_binary_file", ""))
        if not filename or Path(filename).name != filename:
            raise RuntimeError("H60B exporter returned an invalid observation filename.")
        staged_grid = native / filename
        observed = datetime.fromisoformat(str(metadata["observation_time"]).replace("Z", "+00:00"))
        if observed.tzinfo is None:
            raise RuntimeError("H60B observation timestamp is not timezone-aware.")
        epoch = int(observed.astimezone(timezone.utc).timestamp())
        count = validate_grid(staged_grid, epoch)

        # Publish the exact-time archive member first, then update the latest
        # aliases and metadata. Consumers can never see a partial gzip file.
        atomic_copy(staged_grid, destination / filename)
        # Keep the latest alias referenced by exporter metadata in sync with
        # the timestamped archive member. PHP consumes exact-time files, while
        # diagnostics and compatible tooling may still read binary_file.
        latest_alias = native / "latest.h60b.gz"
        if not latest_alias.is_file():
            raise RuntimeError("H60B exporter did not produce its latest binary alias.")
        validate_grid(latest_alias, epoch)
        atomic_copy(latest_alias, destination / "latest.h60b.gz")
        metadata["wet_pixel_count"] = count
        metadata["local_published_at"] = datetime.now(timezone.utc).isoformat().replace("+00:00", "Z")
        temporary_metadata = destination / f"latest.json.tmp.{os.getpid()}"
        temporary_metadata.write_text(json.dumps(metadata, indent=2) + "\n", encoding="utf-8")
        os.replace(temporary_metadata, latest_metadata)

    observations = sorted(destination.glob("????????T????Z.h60b.gz"))
    for obsolete in observations[:-args.keep]:
        obsolete.unlink(missing_ok=True)
    print(
        f"Published local H60B observation {filename}: {count:,} valid wet pixels "
        f"at threshold {args.threshold:g} mm/h."
    )
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as error:
        print(f"H60B local refresh failed: {type(error).__name__}: {error}", file=sys.stderr)
        raise SystemExit(1)
