#!/usr/bin/env python3
"""Discover and fetch the newest H-SAF H60B NetCDF gzip sample using registered FTP credentials."""
from __future__ import annotations
import argparse
import os
import time
from ftplib import FTP, error_perm, all_errors
from pathlib import Path

HOST = "ftphsaf.meteoam.it"
REMOTE_DIR_CANDIDATES = (
    "/products/h60B/h60_cur_mon_data",
    "/products/h60B/h60B_cur_mon_data",
    "/products/h60/h60_cur_mon_data",
    "/h60B/h60_cur_mon_data",
    "/h60B/h60B_cur_mon_data",
    "/h60/h60_cur_mon_data",
)


def directory_listing(ftp: FTP, path: str) -> list[str]:
    try:
        ftp.cwd(path)
        return ftp.nlst()
    except error_perm:
        return []


def locate_product_directory(ftp: FTP, requested: str | None) -> tuple[str, list[str]]:
    if requested:
        try:
            ftp.cwd(requested)
            return ftp.pwd(), ftp.nlst()
        except error_perm as exc:
            raise RuntimeError(f"FTP directory rejected: {requested} ({exc})") from exc

    for candidate in REMOTE_DIR_CANDIDATES:
        entries = directory_listing(ftp, candidate)
        if entries:
            return ftp.pwd(), entries

    # H-SAF accounts may expose the product tree directly at FTP root.
    try:
        ftp.cwd("/")
        root_entries = ftp.nlst()
    except error_perm as exc:
        raise RuntimeError(f"Could not list FTP root: {exc}") from exc

    # Inspect likely product parents and discover the actual *_cur_mon_data folder.
    parents = ["/"]
    for entry in root_entries:
        name = entry.rstrip("/").split("/")[-1]
        if name.lower() in {"products", "h60", "h60b"}:
            parents.append("/" + name if not entry.startswith("/") else entry.rstrip("/"))
    for parent in parents:
        entries = directory_listing(ftp, parent)
        for entry in entries:
            name = entry.rstrip("/").split("/")[-1]
            if name.lower() in {"h60", "h60b"}:
                child = parent.rstrip("/") + "/" + name
                child_entries = directory_listing(ftp, child)
                for subentry in child_entries:
                    subname = subentry.rstrip("/").split("/")[-1].lower()
                    if subname in {"h60_cur_mon_data", "h60b_cur_mon_data"}:
                        path = child.rstrip("/") + "/" + subentry.rstrip("/").split("/")[-1]
                        found = directory_listing(ftp, path)
                        if found:
                            return ftp.pwd(), found

    # Provide actionable server-side visibility without exposing credentials.
    try:
        ftp.cwd("/")
        visible = ftp.nlst()
    except error_perm:
        visible = root_entries
    raise RuntimeError(
        "Could not locate the H60B current-month data folder. "
        f"FTP root entries visible to this account: {', '.join(visible[:80]) or '(none)'}"
    )


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", type=Path, default=Path("storage/h60b-test"))
    parser.add_argument("--host", default=HOST)
    parser.add_argument("--remote-dir", default=None,
                        help="optional exact FTP directory; otherwise discover the H60B data folder")
    args = parser.parse_args()

    user = os.environ.get("HSAF_FTP_USER")
    password = os.environ.get("HSAF_FTP_PASSWORD")
    if not user or not password:
        parser.error("Set HSAF_FTP_USER and HSAF_FTP_PASSWORD in your environment; credentials are not stored in this script.")

    args.out.mkdir(parents=True, exist_ok=True)
    # The H-SAF endpoint can intermittently stall new connections.
    # Retry the complete session and publish only a complete non-empty file.
    last_error: Exception | None = None
    target: Path | None = None
    for attempt in range(1, 4):
        try:
            with FTP(args.host, timeout=90) as ftp:
                ftp.login(user, password)
                remote_path, names = locate_product_directory(ftp, args.remote_dir)
                print(f"Using H-SAF directory: {remote_path}")
                samples = [n for n in names if n.lower().endswith(".nc.gz")]
                if not samples:
                    raise RuntimeError(f"No .nc.gz samples found in {remote_path}; visible entries: {', '.join(names[:40])}")
                chosen = sorted(samples)[-1]
                target = args.out / Path(chosen).name
                partial = target.with_suffix(target.suffix + ".part")
                print(f"Downloading {chosen} -> {target} (attempt {attempt}/3)")
                with partial.open("wb") as handle:
                    ftp.retrbinary(f"RETR {chosen}", handle.write, blocksize=1024 * 128)
                if partial.stat().st_size == 0:
                    raise RuntimeError(f"FTP returned an empty file for {chosen}")
                partial.replace(target)
            break
        except (OSError, all_errors, TimeoutError) as exc:
            last_error = exc
            if attempt == 3:
                raise RuntimeError(f"H-SAF FTP unavailable after {attempt} attempts: {exc}") from exc
            delay = attempt * 15
            print(f"FTP attempt {attempt} failed: {exc}; retrying in {delay}s", flush=True)
            time.sleep(delay)
    if target is None or not target.exists():
        raise RuntimeError(f"H-SAF download did not complete: {last_error}")
    print(f"Saved: {target} ({target.stat().st_size:,} bytes)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
