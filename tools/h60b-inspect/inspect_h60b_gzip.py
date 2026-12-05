#!/usr/bin/env python3
"""Check a H60B .nc.gz archive and decompress it to a neighboring .nc file."""
from __future__ import annotations
import argparse
import gzip
import hashlib
from pathlib import Path


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("file", type=Path)
    parser.add_argument("--keep-nc", action="store_true", help="Keep the decompressed .nc file (default: keep it)")
    args = parser.parse_args()
    source = args.file
    if not source.is_file():
        parser.error(f"File not found: {source}")

    digest = hashlib.sha256()
    count = 0
    target = source.with_suffix("") if source.name.endswith(".gz") else source.with_name(source.name + ".unpacked")
    try:
        with gzip.open(source, "rb") as inp, target.open("wb") as out:
            first = inp.read(8)
            if not first:
                raise RuntimeError("Gzip stream is empty")
            out.write(first)
            digest.update(first)
            count += len(first)
            while True:
                chunk = inp.read(1024 * 1024)
                if not chunk:
                    break
                out.write(chunk)
                digest.update(chunk)
                count += len(chunk)
    except (OSError, EOFError) as exc:
        target.unlink(missing_ok=True)
        raise RuntimeError(f"Gzip validation/decompression failed: {exc}") from exc

    with target.open("rb") as handle:
        signature = handle.read(8)
    valid_nc = signature.startswith(b"CDF") or signature == b"\x89HDF\r\n\x1a\n"
    print(f"Archive: {source}")
    print(f"Uncompressed: {target}")
    print(f"Uncompressed bytes: {count:,}")
    print(f"SHA-256: {digest.hexdigest()}")
    print(f"NetCDF signature: {'recognized' if valid_nc else 'UNKNOWN'} ({signature!r})")
    if not valid_nc:
        raise SystemExit("Output does not begin with a recognized classic NetCDF or NetCDF4 signature.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
