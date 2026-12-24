#!/usr/bin/env python3
"""Safely extract downloaded EUMETSAT ZIP products into a private staging folder."""
from __future__ import annotations
import argparse, shutil, stat, sys, zipfile
from pathlib import Path, PurePosixPath

def extract_archives(source: Path, destination: Path) -> tuple[int, int]:
    source = source.resolve(strict=True)
    if not source.is_dir():
        raise RuntimeError("Download path is not a directory.")
    destination.mkdir(mode=0o700, parents=True, exist_ok=True)
    destination = destination.resolve(strict=True)
    archives = sorted(p for p in source.rglob("*") if p.is_file() and p.suffix.lower() == ".zip")
    if not archives:
        raise RuntimeError("No EUMETSAT ZIP product archives were downloaded.")
    extracted, seen = 0, set()
    for archive in archives:
        try:
            with zipfile.ZipFile(archive) as bundle:
                for member in bundle.infolist():
                    raw = member.filename
                    normalized = raw.replace("\\", "/")
                    path = PurePosixPath(normalized)
                    if (not raw or "\x00" in raw or path.is_absolute()
                        or any(part in ("", ".", "..") for part in path.parts)
                        or (len(normalized) >= 2 and normalized[1] == ":")):
                        raise RuntimeError(f"Unsafe archive entry path: {raw!r}")
                    mode = (member.external_attr >> 16) & 0o170000
                    if mode == stat.S_IFLNK:
                        raise RuntimeError(f"Archive symlink entry is not permitted: {raw}")
                    target = destination.joinpath(*path.parts)
                    if destination not in target.parents:
                        raise RuntimeError(f"Archive entry escapes staging directory: {raw}")
                    # EUMETSAT repeats these catalogue files at the root of
                    # every product ZIP. They are not decoder input.
                    if len(path.parts) == 1 and path.name.lower() in {"manifest.xml", "eopmetadata.xml"}:
                        continue
                    if member.is_dir():
                        target.mkdir(mode=0o700, parents=True, exist_ok=True)
                        continue
                    target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                    parent = target.parent.resolve(strict=True)
                    if parent != destination and destination not in parent.parents:
                        raise RuntimeError(f"Archive entry escapes staging directory: {raw}")
                    if target in seen or target.exists():
                        raise RuntimeError(f"Duplicate archive output path: {raw}")
                    seen.add(target)
                    with bundle.open(member) as src, target.open("xb") as dst:
                        shutil.copyfileobj(src, dst, 1024 * 1024)
                    if target.stat().st_size != member.file_size:
                        raise RuntimeError(f"Extracted size mismatch: {raw}")
                    extracted += 1
        except zipfile.BadZipFile as error:
            raise RuntimeError(f"Invalid downloaded ZIP archive: {archive.name}") from error
    if not extracted:
        raise RuntimeError("Product archives contained no files.")
    return extracted, len(archives)

def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("download_dir", type=Path)
    parser.add_argument("extract_dir", type=Path)
    args = parser.parse_args()
    count, archives = extract_archives(args.download_dir, args.extract_dir)
    print(f"Extracted {count} files from {archives} product archive(s).")
    return 0

if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as error:
        print(f"MTG-LI archive extraction failed: {type(error).__name__}: {error}", file=sys.stderr)
        raise SystemExit(1)
