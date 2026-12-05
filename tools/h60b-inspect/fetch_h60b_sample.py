#!/usr/bin/env python3
"""Fetch one recent H-SAF H60B NetCDF gzip sample using registered FTP credentials."""
from __future__ import annotations
import argparse
import os
from ftplib import FTP
from pathlib import Path

HOST = "ftphsaf.meteoam.it"
REMOTE_DIR = "/products/h60B/h60_cur_mon_data/"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test"))
    parser.add_argument("--host", default=HOST)
    parser.add_argument("--remote-dir", default=REMOTE_DIR)
    args = parser.parse_args()

    user = os.environ.get("HSAF_FTP_USER")
    password = os.environ.get("HSAF_FTP_PASSWORD")
    if not user or not password:
        parser.error("Set HSAF_FTP_USER and HSAF_FTP_PASSWORD in your environment; credentials are not stored in this script.")

    args.out.mkdir(parents=True, exist_ok=True)
    with FTP(args.host, timeout=45) as ftp:
        ftp.login(user, password)
        ftp.cwd(args.remote_dir)
        names = [n for n in ftp.nlst() if n.lower().endswith(".nc.gz")]
        if not names:
            raise RuntimeError(f"No .nc.gz samples found in {args.remote_dir}")
        # H-SAF product filenames normally carry their observation time; lexical sort picks latest.
        chosen = sorted(names)[-1]
        target = args.out / Path(chosen).name
        print(f"Downloading {chosen} -> {target}")
        with target.open("wb") as handle:
            ftp.retrbinary(f"RETR {chosen}", handle.write, blocksize=1024 * 128)
    print(f"Saved: {target} ({target.stat().st_size:,} bytes)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
