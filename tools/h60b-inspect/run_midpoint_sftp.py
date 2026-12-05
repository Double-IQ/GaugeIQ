#!/usr/bin/env python3
"""Build one cPanel-requested midpoint sequence and return it over pinned SFTP."""
from __future__ import annotations

import argparse
import json
import os
import posixpath
import stat
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path

import paramiko

ROOT = Path(__file__).resolve().parent


def time_key(value: str) -> str:
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if parsed.tzinfo is None:
        raise ValueError("SFTP job timestamps must include a timezone")
    return parsed.astimezone(timezone.utc).strftime("%Y%m%d%H%M")


def remote_exists(sftp: paramiko.SFTPClient, path: str) -> bool:
    try:
        sftp.stat(path)
        return True
    except OSError:
        return False


def mkdirs(sftp: paramiko.SFTPClient, path: str) -> None:
    parts = []
    current = path
    while current not in ("", "/"):
        if remote_exists(sftp, current):
            break
        parts.append(current)
        current = posixpath.dirname(current)
    for directory in reversed(parts):
        try:
            sftp.mkdir(directory)
        except OSError:
            if not remote_exists(sftp, directory):
                raise



def remove_remote_tree(sftp: paramiko.SFTPClient, remote: str) -> None:
    try:
        attributes = sftp.stat(remote)
    except OSError:
        return
    if stat.S_ISDIR(attributes.st_mode):
        for item in sftp.listdir_attr(remote):
            if item.filename not in (".", ".."):
                remove_remote_tree(sftp, posixpath.join(remote, item.filename))
        sftp.rmdir(remote)
    else:
        sftp.remove(remote)

def download_tree(sftp: paramiko.SFTPClient, remote: str, local: Path) -> None:
    attributes = sftp.stat(remote)
    if not stat.S_ISDIR(attributes.st_mode):
        local.parent.mkdir(parents=True, exist_ok=True)
        sftp.get(remote, str(local))
        return
    local.mkdir(parents=True, exist_ok=True)
    for item in sftp.listdir_attr(remote):
        if item.filename in (".", ".."):
            continue
        download_tree(sftp, posixpath.join(remote, item.filename), local / item.filename)


def upload_tree(sftp: paramiko.SFTPClient, local: Path, remote: str) -> None:
    mkdirs(sftp, remote)
    for item in local.iterdir():
        target = posixpath.join(remote, item.name)
        if item.is_dir():
            upload_tree(sftp, item, target)
        else:
            sftp.put(str(item), target)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--remote-root", required=True,
                        help="Absolute cPanel path to storage/weather-map-cache/eumetsat")
    parser.add_argument("--location-id", type=int, default=1)
    args = parser.parse_args()

    required = ("CPANEL_SFTP_HOST", "CPANEL_SFTP_PORT", "CPANEL_SFTP_USER",
                "CPANEL_SFTP_PRIVATE_KEY", "CPANEL_SFTP_KNOWN_HOSTS",
                "HSAF_FTP_USER", "HSAF_FTP_PASSWORD")
    missing = [name for name in required if not os.environ.get(name)]
    if missing:
        raise RuntimeError("Missing GitHub Actions secrets: " + ", ".join(missing))

    remote_root = args.remote_root.rstrip("/")
    if not remote_root.startswith("/"):
        raise ValueError("CPANEL_SFTP_TARGET must be an absolute server path")

    with tempfile.TemporaryDirectory(prefix="gaugeiq-midpoint-") as temp:
        work = Path(temp)
        key_file = work / "id_key"
        known_hosts = work / "known_hosts"
        key_file.write_text(os.environ["CPANEL_SFTP_PRIVATE_KEY"], encoding="utf-8")
        key_file.chmod(0o600)
        known_hosts.write_text(os.environ["CPANEL_SFTP_KNOWN_HOSTS"].strip() + "\n", encoding="utf-8")

        client = paramiko.SSHClient()
        client.load_host_keys(str(known_hosts))
        client.set_missing_host_key_policy(paramiko.RejectPolicy())
        client.connect(
            hostname=os.environ["CPANEL_SFTP_HOST"],
            port=int(os.environ.get("CPANEL_SFTP_PORT", "22")),
            username=os.environ["CPANEL_SFTP_USER"],
            key_filename=str(key_file),
            allow_agent=False,
            look_for_keys=False,
            timeout=25,
            banner_timeout=25,
            auth_timeout=25,
        )
        try:
            sftp = client.open_sftp()
            request_path = posixpath.join(remote_root, "midpoint-jobs", f"location-{args.location_id}.json")
            request_file = work / "request.json"
            sftp.get(request_path, str(request_file))
            request = json.loads(request_file.read_text(encoding="utf-8"))
            if int(request.get("locationId", 0)) != args.location_id:
                raise ValueError("The cPanel midpoint request has a mismatched location ID")
            job_id = str(request.get("jobId", ""))
            region_hash = str(request.get("regionHash", ""))
            times = request.get("times")
            bounds = request.get("bounds")
            if len(job_id) != 32 or any(ch not in "0123456789abcdef" for ch in job_id):
                raise ValueError("The cPanel midpoint request has an invalid job ID")
            if len(region_hash) != 64 or any(ch not in "0123456789abcdef" for ch in region_hash):
                raise ValueError("The cPanel midpoint request has an invalid region hash")
            source_prepared_at = request.get("sourcePreparedAt")
            if (not isinstance(times, list) or len(times) != 4 or
                    not isinstance(bounds, list) or len(bounds) != 4 or
                    not isinstance(source_prepared_at, list) or len(source_prepared_at) != 4):
                raise ValueError("The cPanel midpoint request is missing its four timestamps, source generations or region bounds")

            final_remote = posixpath.join(remote_root, "midpoint-incoming",
                                          str(args.location_id), job_id)
            if remote_exists(sftp, posixpath.join(final_remote, "manifest.json")):
                print(f"Midpoint package already uploaded for job {job_id}; skipping")
                return 0

            cloud_root = work / "cloud-endpoints"
            for timestamp in times:
                key = time_key(str(timestamp))
                remote_cloud = posixpath.join(remote_root, region_hash, key, "cloud_cover")
                download_tree(sftp, remote_cloud, cloud_root / key)

            rainfall_dir = work / "h60b"
            rainfall_dir.mkdir()
            subprocess.run([
                sys.executable, str(ROOT / "fetch_h60b_observations.py"),
                "--times", *(str(value) for value in times),
                "--out", str(rainfall_dir),
            ], check=True, env=os.environ.copy())
            rainfall_files = sorted(rainfall_dir.glob("*.nc.gz"))
            if len(rainfall_files) != 4:
                raise RuntimeError(f"Expected four exact H60B endpoint files, found {len(rainfall_files)}")

            output = work / "midpoint-package"
            subprocess.run([
                sys.executable, str(ROOT / "build_midpoint_sequence.py"),
                "--times", *(str(value) for value in times),
                "--rainfall-files", *(str(value) for value in rainfall_files),
                "--cloud-root", str(cloud_root),
                "--output", str(output),
                "--bounds", *(str(value) for value in bounds),
                "--min-zoom", str(int(request.get("minZoom", 2))),
                "--max-zoom", str(int(request.get("maxZoom", 4))),
                "--job-id", job_id,
                "--location-id", str(args.location_id),
                "--region-hash", region_hash,
                "--source-prepared-at", *(str(value) for value in source_prepared_at),
            ], check=True, env=os.environ.copy())

            staging_remote = posixpath.join(remote_root, "midpoint-incoming",
                                            str(args.location_id), f".{job_id}.uploading")
            mkdirs(sftp, posixpath.dirname(staging_remote))
            # Remove only a hidden incomplete staging directory from a prior retry.
            remove_remote_tree(sftp, staging_remote)
            upload_tree(sftp, output, staging_remote)
            sftp.rename(staging_remote, final_remote)
            print(f"Uploaded complete three-midpoint package for job {job_id}")
            sftp.close()
        finally:
            client.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
