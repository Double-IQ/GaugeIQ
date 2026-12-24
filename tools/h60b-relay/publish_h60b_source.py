#!/usr/bin/env python3
"""Fetch recent original H60B NetCDF files and publish a bounded HTTPS archive."""
from __future__ import annotations
import ftplib
import json
import os
import re
import shutil
import subprocess
import tempfile
from datetime import datetime, timezone
from pathlib import Path

HOST = "ftphsaf.meteoam.it"
REMOTE_CANDIDATES = (
    "/products/h60/h60_cur_mon_data",
    "products/h60/h60_cur_mon_data",
    "/h60/h60_cur_mon_data",
    "h60/h60_cur_mon_data",
)
PATTERN = re.compile(r"^h60_(\d{8})_(\d{4})_fdk\.nc\.gz$")
MAX_FRAMES = 4
BRANCH = "h60b-source"

def enter_h60b_directory(ftp, registered_directory: str = "") -> str:
    """Use the provider-registered directory first, then known account layouts."""
    try:
        starting_directory = ftp.pwd()
    except Exception as error:
        starting_directory = f"(PWD unavailable: {error})"
    failures = []
    candidates = []
    registered_directory = registered_directory.strip()
    if registered_directory:
        candidates.append(registered_directory)
    candidates.extend(path for path in REMOTE_CANDIDATES if path != registered_directory)
    for candidate in candidates:
        try:
            ftp.cwd(candidate)
            print(
                f"Using H60B FTP directory {candidate!r}; "
                f"account started in {starting_directory!r}"
            )
            return candidate
        except ftplib.error_perm as error:
            failures.append(f"{candidate!r}: {error}")
    raise RuntimeError(
        "H-SAF FTP login succeeded, but no documented H60B data directory "
        f"was accessible from {starting_directory!r}. Attempts: " + "; ".join(failures)
    )

def main() -> None:
    user = os.environ.get("HSAF_FTP_USER", "").strip()
    password = os.environ.get("HSAF_FTP_PASSWORD", "")
    if not user or not password:
        raise SystemExit("Missing HSAF_FTP_USER or HSAF_FTP_PASSWORD repository secret.")

    with tempfile.TemporaryDirectory(prefix="gaugeiq-h60b-relay-") as temp:
        root = Path(temp)
        source = root / "source"
        source.mkdir()
        with ftplib.FTP(HOST, timeout=45) as ftp:
            ftp.login(user, password)
            ftp.set_pasv(True)
            registered_directory = os.environ.get("HSAF_FTP_REMOTE_DIR", "").strip()
            enter_h60b_directory(ftp, registered_directory)
            names = sorted(n for n in ftp.nlst() if PATTERN.fullmatch(Path(n).name))
            if not names:
                raise RuntimeError("No H60B NetCDF files listed in the selected provider directory.")
            selected = names[-MAX_FRAMES:]
            frames = []
            for name in selected:
                filename = Path(name).name
                target = source / filename
                with target.open("wb") as handle:
                    ftp.retrbinary(f"RETR {filename}", handle.write, blocksize=131072)
                if target.stat().st_size < 100:
                    raise RuntimeError(f"Downloaded H60B file is unexpectedly small: {filename}")
                with target.open("rb") as handle:
                    if handle.read(2) != b"\x1f\x8b":
                        raise RuntimeError(f"H60B source is not gzip-compressed: {filename}")
                stamp = PATTERN.fullmatch(filename)
                assert stamp
                observed = datetime.strptime(stamp.group(1) + stamp.group(2), "%Y%m%d%H%M").replace(tzinfo=timezone.utc)
                frames.append({
                    "time": observed.isoformat().replace("+00:00", "Z"),
                    "source_file": filename,
                    "file": f"observations/{filename}",
                    "size_bytes": target.stat().st_size,
                })
                print(f"Retrieved {filename} ({target.stat().st_size:,} bytes)")

        publish = root / "publish"
        remote = f"https://x-access-token:{os.environ['GITHUB_TOKEN']}@github.com/{os.environ['GITHUB_REPOSITORY']}.git"
        subprocess.run(["git", "init", "-b", BRANCH, str(publish)], check=True, capture_output=True)
        subprocess.run(["git", "-C", str(publish), "config", "user.name", "GaugeIQ H60B Source Bot"], check=True)
        subprocess.run(["git", "-C", str(publish), "config", "user.email", "actions@users.noreply.github.com"], check=True)
        subprocess.run(["git", "-C", str(publish), "remote", "add", "origin", remote], check=True)
        observations = publish / "observations"
        observations.mkdir(parents=True)
        for path in source.iterdir():
            shutil.copy2(path, observations / path.name)
        latest = frames[-1]
        manifest = {
            "source": "H-SAF H60B original NetCDF",
            "generated_at": datetime.now(timezone.utc).isoformat().replace("+00:00", "Z"),
            "latest_source_file": latest["source_file"],
            "frames": list(reversed(frames)),
        }
        (publish / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        (publish / "latest.json").write_text(json.dumps(latest, indent=2) + "\n", encoding="utf-8")
        subprocess.run(["git", "-C", str(publish), "add", "-A"], check=True)
        subprocess.run(["git", "-C", str(publish), "commit", "-m", "Publish recent H60B source NetCDF"], check=True)
        subprocess.run(["git", "-C", str(publish), "push", "--force", remote, f"HEAD:{BRANCH}"], check=True)
        print(f"Published {len(frames)} original H60B NetCDF files to {BRANCH}; newest={latest['source_file']}")

if __name__ == "__main__":
    main()
