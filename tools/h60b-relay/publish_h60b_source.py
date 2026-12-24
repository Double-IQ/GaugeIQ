#!/usr/bin/env python3
"""Publish a rolling, failure-safe H-SAF H60B NetCDF source archive."""
from __future__ import annotations

import ftplib
import json
import os
import re
import shutil
import subprocess
import tempfile
from datetime import datetime, timedelta, timezone
from pathlib import Path

HOST = "ftphsaf.meteoam.it"
REMOTE_CANDIDATES = (
    "/products/h60/h60_cur_mon_data",
    "products/h60/h60_cur_mon_data",
    "/h60/h60_cur_mon_data",
    "h60/h60_cur_mon_data",
)
PATTERN = re.compile(r"^h60_(\d{8})_(\d{4})_fdk\.nc\.gz$")
ARCHIVE_WINDOW_HOURS = 12
BRANCH = "h60b-source"


def source_time(filename: str) -> datetime | None:
    match = PATTERN.fullmatch(Path(filename).name)
    if not match:
        return None
    return datetime.strptime(match.group(1) + match.group(2), "%Y%m%d%H%M").replace(tzinfo=timezone.utc)


def select_recent_sources(names: list[str], latest_known: datetime, window_hours: int = ARCHIVE_WINDOW_HOURS) -> list[str]:
    """Select by observation-time coverage, not by an arbitrary file count."""
    cutoff = latest_known - timedelta(hours=window_hours)
    return sorted(
        (Path(name).name for name in names if source_time(Path(name).name) is not None
         and source_time(Path(name).name) >= cutoff),
        key=lambda name: source_time(name),
    )


def is_valid_gzip(path: Path) -> bool:
    try:
        if not path.is_file() or path.stat().st_size < 100:
            return False
        with path.open("rb") as handle:
            return handle.read(2) == b"\x1f\x8b"
    except OSError:
        return False


def enter_h60b_directory(ftp) -> str:
    """Resolve the documented H60B path across full-root and chrooted FTP accounts."""
    try:
        starting_directory = ftp.pwd()
    except Exception as error:
        starting_directory = f"(PWD unavailable: {error})"
    failures = []
    for candidate in REMOTE_CANDIDATES:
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


def git_run(publish: Path, *args: str, check: bool = True) -> subprocess.CompletedProcess:
    return subprocess.run(["git", "-C", str(publish), *args], check=check, text=True, capture_output=True)


def prepare_archive_branch(publish: Path, remote: str) -> None:
    subprocess.run(["git", "init", "-b", BRANCH, str(publish)], check=True, capture_output=True)
    git_run(publish, "config", "user.name", "GaugeIQ H60B Source Bot")
    git_run(publish, "config", "user.email", "actions@users.noreply.github.com")
    git_run(publish, "remote", "add", "origin", remote)
    probe = git_run(publish, "ls-remote", "--exit-code", "origin", f"refs/heads/{BRANCH}", check=False)
    if probe.returncode == 0:
        git_run(publish, "fetch", "--depth=1", "origin", f"refs/heads/{BRANCH}")
        git_run(publish, "checkout", "-B", BRANCH, "FETCH_HEAD")
    elif probe.returncode != 2:
        raise RuntimeError("Could not safely inspect the existing H60B source archive branch: " + probe.stderr.strip())


def main() -> None:
    user = os.environ.get("HSAF_FTP_USER", "").strip()
    password = os.environ.get("HSAF_FTP_PASSWORD", "")
    if not user or not password:
        raise SystemExit("Missing HSAF_FTP_USER or HSAF_FTP_PASSWORD repository secret.")

    with tempfile.TemporaryDirectory(prefix="gaugeiq-h60b-relay-") as temp:
        root = Path(temp)
        publish = root / "publish"
        remote = (
            f"https://x-access-token:{os.environ['GITHUB_TOKEN']}@github.com/"
            f"{os.environ['GITHUB_REPOSITORY']}.git"
        )
        prepare_archive_branch(publish, remote)
        observations = publish / "observations"
        observations.mkdir(parents=True, exist_ok=True)

        with ftplib.FTP(HOST, timeout=45) as ftp:
            ftp.login(user, password)
            ftp.set_pasv(True)
            enter_h60b_directory(ftp)
            names = sorted(
                Path(name).name for name in ftp.nlst()
                if PATTERN.fullmatch(Path(name).name)
            )
            if not names:
                raise RuntimeError("No H60B NetCDF files were listed by H-SAF.")

            listed_times = [source_time(name) for name in names]
            existing_times = [
                source_time(path.name) for path in observations.iterdir()
                if path.is_file() and source_time(path.name) is not None
            ]
            known_times = [value for value in listed_times + existing_times if value is not None]
            latest_known = max(known_times)
            selected = select_recent_sources(names, latest_known)
            print(
                f"H-SAF listed {len(names)} source files; retaining the rolling "
                f"{ARCHIVE_WINDOW_HOURS}-hour observation window "
                f"({len(selected)} listed files selected)."
            )

            download_failures = []
            downloaded = 0
            for filename in selected:
                target = observations / filename
                if is_valid_gzip(target):
                    continue
                temporary = target.with_suffix(target.suffix + ".download")
                try:
                    with temporary.open("wb") as handle:
                        ftp.retrbinary(f"RETR {filename}", handle.write, blocksize=131072)
                    if not is_valid_gzip(temporary):
                        raise RuntimeError("download is too small or is not gzip-compressed")
                    temporary.replace(target)
                    downloaded += 1
                    print(f"Retrieved {filename} ({target.stat().st_size:,} bytes)")
                except Exception as error:
                    temporary.unlink(missing_ok=True)
                    download_failures.append(filename)
                    print(f"WARNING: could not retrieve {filename}: {error}")
            if download_failures:
                print(
                    f"WARNING: {len(download_failures)} source download(s) failed; "
                    "the existing archive will be retained without pruning."
                )

        # Keep previously published valid files as well as newly retrieved files.
        valid_files = []
        for path in observations.iterdir():
            if not path.is_file() or source_time(path.name) is None:
                continue
            if is_valid_gzip(path):
                valid_files.append(path)
            else:
                path.unlink(missing_ok=True)

        if not valid_files:
            raise RuntimeError("No valid H60B source files are available; previous publication was not replaced.")

        # Prune only after a complete successful retrieval pass. A partial FTP
        # failure must never remove the last known-good source observations.
        if not download_failures:
            cutoff = latest_known - timedelta(hours=ARCHIVE_WINDOW_HOURS)
            for path in valid_files:
                observed = source_time(path.name)
                if observed is not None and observed < cutoff:
                    path.unlink()
            valid_files = [path for path in observations.iterdir() if path.is_file() and source_time(path.name) and is_valid_gzip(path)]

        frames = []
        for path in sorted(valid_files, key=lambda item: source_time(item.name), reverse=True):
            observed = source_time(path.name)
            assert observed is not None
            frames.append({
                "time": observed.isoformat().replace("+00:00", "Z"),
                "source_file": path.name,
                "file": f"observations/{path.name}",
                "size_bytes": path.stat().st_size,
            })
        latest = frames[0]
        manifest = {
            "source": "H-SAF H60B original NetCDF",
            "generated_at": datetime.now(timezone.utc).isoformat().replace("+00:00", "Z"),
            "archive_window_hours": ARCHIVE_WINDOW_HOURS,
            "latest_source_file": latest["source_file"],
            "latest_observation_at": latest["time"],
            "listed_source_file_count": len(names),
            "downloaded_source_file_count": downloaded,
            "download_failures": download_failures,
            "frames": frames,
        }
        (publish / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        (publish / "latest.json").write_text(json.dumps(latest, indent=2) + "\n", encoding="utf-8")
        git_run(publish, "add", "-A")
        git_run(publish, "commit", "-m", "Publish rolling H60B source observation archive")
        git_run(publish, "push", "--force", "origin", f"HEAD:{BRANCH}")
        print(
            f"Published {len(frames)} valid H60B source observations "
            f"({downloaded} newly downloaded) to {BRANCH}; newest={latest['source_file']}."
        )


if __name__ == "__main__":
    main()
