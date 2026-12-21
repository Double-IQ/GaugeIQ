#!/usr/bin/env python3
"""Discover and fetch the newest H-SAF H60B NetCDF gzip sample using registered FTP credentials."""
from __future__ import annotations
import argparse
import os
import socket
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
    parser.add_argument("--count", type=int, default=1,
                        help="download this many newest observations (1-12), oldest first")
    parser.add_argument('--known-source', default='', help='published H60B source filename; skip normal runs when unchanged')
    args = parser.parse_args()
    if args.count < 1 or args.count > 20:
        parser.error("--count must be between 1 and 20")

    user = os.environ.get("HSAF_FTP_USER")
    password = os.environ.get("HSAF_FTP_PASSWORD")
    if not user or not password:
        parser.error("Set HSAF_FTP_USER and HSAF_FTP_PASSWORD in your environment; credentials are not stored in this script.")

    args.out.mkdir(parents=True, exist_ok=True)
    def set_workflow_output(name: str, value: str) -> None:
        output_path = os.environ.get('GITHUB_OUTPUT')
        if output_path:
            with open(output_path, 'a', encoding='utf-8') as output:
                output.write(f'{name}={value}\\n')
    partial = None
    saved: list[Path] = []
    for attempt in range(1, 4):
        try:
            with FTP(timeout=75) as ftp:
                ftp.connect(args.host, 21, timeout=75)
                ftp.login(user, password)
                ftp.set_pasv(True)
                remote_path, names = locate_product_directory(ftp, args.remote_dir)
                print(f"Using H-SAF directory: {remote_path}")
                samples = sorted(n for n in names if n.lower().endswith(".nc.gz"))
                if not samples:
                    raise RuntimeError(f"No .nc.gz samples found in {remote_path}; visible entries: {', '.join(names[:40])}")
                newest_source = Path(samples[-1]).name
                if args.count == 1 and args.known_source and newest_source == Path(args.known_source).name:
                    print(f'No new H60B observation; newest source remains {newest_source}. Skipping download and decode.')
                    set_workflow_output('new_observation', 'false')
                    return 0
                set_workflow_output('new_observation', 'true')
                chosen_samples = samples[-args.count:]
                for chosen in chosen_samples:
                    target = args.out / Path(chosen).name
                    partial = target.with_suffix(target.suffix + ".part")
                    if target.is_file() and target.stat().st_size > 0:
                        saved.append(target)
                        continue
                    print(f"Downloading {chosen} -> {target} (attempt {attempt}/3)")
                    with partial.open("wb") as handle:
                        ftp.retrbinary(f"RETR {chosen}", handle.write, blocksize=1024 * 128)
                    partial.replace(target)
                    saved.append(target)
                break
        except all_errors as exc:
            if partial is not None:
                partial.unlink(missing_ok=True)
            if attempt == 3:
                raise RuntimeError(
                    f"H-SAF FTP unavailable after {attempt} attempts; last error: {type(exc).__name__}: {exc}"
                ) from exc
            delay = attempt * 15
            print(f"H-SAF FTP attempt {attempt} failed ({type(exc).__name__}: {exc}); retrying in {delay}s")
            time.sleep(delay)
    if not saved:
        raise RuntimeError("H-SAF FTP returned no native observations.")
    for path in saved:
        print(f"Saved: {path} ({path.stat().st_size:,} bytes)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
