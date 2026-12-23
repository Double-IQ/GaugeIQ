#!/usr/bin/env python3
from __future__ import annotations
import importlib.util, tempfile, zipfile
from pathlib import Path

script = Path(__file__).resolve().parents[1] / "tools" / "mtg-lightning" / "extract_product_archives.py"
spec = importlib.util.spec_from_file_location("mtg_extract", script)
module = importlib.util.module_from_spec(spec)
assert spec and spec.loader
spec.loader.exec_module(module)

with tempfile.TemporaryDirectory(prefix="gaugeiq-mtg-extract-test-") as temp:
    root = Path(temp)
    downloads, output = root / "downloads", root / "output"
    downloads.mkdir()
    with zipfile.ZipFile(downloads / "valid.zip", "w") as archive:
        archive.writestr("BODY/chunk-BODY.nc", b"netcdf-data")
        archive.writestr("TRAIL/summary.nc", b"summary")
    count, archives = module.extract_archives(downloads, output)
    assert (count, archives) == (2, 1)
    assert (output / "BODY/chunk-BODY.nc").read_bytes() == b"netcdf-data"

    unsafe = root / "unsafe"
    unsafe.mkdir()
    with zipfile.ZipFile(unsafe / "traversal.zip", "w") as archive:
        archive.writestr("../escape.txt", b"no")
    try:
        module.extract_archives(unsafe, root / "unsafe-output")
    except RuntimeError as error:
        assert "Unsafe archive entry" in str(error)
    else:
        raise AssertionError("Path traversal archive was accepted")
    assert not (root / "escape.txt").exists()

print("PASS: valid multi-file extraction and traversal rejection.")
