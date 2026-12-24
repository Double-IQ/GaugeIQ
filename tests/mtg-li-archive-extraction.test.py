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
    with zipfile.ZipFile(downloads / "product-1.zip", "w") as archive:
        archive.writestr("manifest.xml", b"catalogue-manifest")
        archive.writestr("EOPMetadata.xml", b"product-metadata-1")
        archive.writestr("BODY/chunk-1-BODY.nc", b"netcdf-data-1")
    with zipfile.ZipFile(downloads / "product-2.zip", "w") as archive:
        archive.writestr("manifest.xml", b"catalogue-manifest")
        archive.writestr("EOPMetadata.xml", b"product-metadata-2")
        archive.writestr("BODY/chunk-2-BODY.nc", b"netcdf-data-2")
    count, archives = module.extract_archives(downloads, output)
    assert (count, archives) == (2, 2)
    assert (output / "BODY/chunk-1-BODY.nc").read_bytes() == b"netcdf-data-1"
    assert (output / "BODY/chunk-2-BODY.nc").read_bytes() == b"netcdf-data-2"
    assert not (output / "EOPMetadata.xml").exists()
    assert not (output / "manifest.xml").exists()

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
