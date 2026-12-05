#!/usr/bin/env python3
"""Fetch the exact four H-SAF H60B endpoint files for a server-published schedule."""
from __future__ import annotations

import argparse
import os
import re
import time
from datetime import datetime, timezone
from ftplib import FTP
from pathlib import Path

from fetch_h60b_sample import HOST, locate_product_directory


def parse_time(value: str) -> datetime:
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if parsed.tzinfo is None:
        raise ValueError(f"Timestamp must include a timezone: {value}")
    return parsed.astimezone(timezone.utc)


def fetch(times: list[str], output: Path, remote_dir: str | None = None) -> list[Path]:
    user, password = os.environ.get("HSAF_FTP_USER"), os.environ.get("HSAF_FTP_PASSWORD")
    if not user or not password:
        raise RuntimeError("HSAF_FTP_USER and HSAF_FTP_PASSWORD must be configured as repository secrets")
    parsed = [parse_time(value) for value in times]
    if len(parsed) != 4 or any(parsed[i] >= parsed[i + 1] for i in range(3)):
        raise ValueError("Exactly four chronological timestamps are required")
    output.mkdir(parents=True, exist_ok=True)
    results = []
    with FTP(HOST, timeout=90) as ftp:
        ftp.login(user, password)
        directory, entries = locate_product_directory(ftp, remote_dir)
        names = {Path(entry).name for entry in entries}
        for timestamp in parsed:
            stamp = timestamp.strftime("%Y%m%d_%H%M")
            expected = f"h60_{stamp}_fdk.nc.gz"
            matches = [name for name in names if name == expected]
            if len(matches) != 1:
                # Some H-SAF deployments use a product prefix variant. Accept
                # only a unique exact timestamp match, never the newest file.
                matches = [name for name in names
                           if re.search(rf"(?<!\d){re.escape(stamp)}(?!\d)", name)
                           and name.lower().endswith(".nc.gz")]
            if len(matches) != 1:
                raise RuntimeError(
                    f"Expected one H60B product for {timestamp.isoformat()}, found {len(matches)} in {directory}"
                )
            name = matches[0]
            target = output / name
            partial = target.with_suffix(target.suffix + ".part")
            print(f"Fetching exact H60B endpoint {name}", flush=True)
            with partial.open("wb") as handle:
                ftp.retrbinary(f"RETR {name}", handle.write, blocksize=1024 * 128)
            if partial.stat().st_size == 0:
                partial.unlink(missing_ok=True)
                raise RuntimeError(f"H-SAF returned an empty endpoint file: {name}")
            partial.replace(target)
            results.append(target)
    return results


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--times", nargs=4, required=True)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--remote-dir")
    args = parser.parse_args()
    files = fetch(args.times, args.out, args.remote_dir)
    for path in files:
        print(f"Saved {path} ({path.stat().st_size:,} bytes)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
