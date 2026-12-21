#!/usr/bin/env python3
"""Isolated tests for safe MTG-LI product archive extraction."""
from __future__ import annotations

import tempfile
import unittest
import zipfile
from pathlib import Path

from refresh_lightning_local import safe_extract_archives


class LightningArchiveTests(unittest.TestCase):
    def test_extracts_product_members_inside_staging_directory(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            downloads = root / "downloads"
            downloads.mkdir()
            with zipfile.ZipFile(downloads / "product.zip", "w") as archive:
                archive.writestr("BODY/chunk-BODY.nc", b"netcdf-fixture")
                archive.writestr("TRAIL/summary.nc", b"summary")
            output = root / "netcdf"
            self.assertEqual(safe_extract_archives(downloads, output), 2)
            self.assertEqual((output / "BODY" / "chunk-BODY.nc").read_bytes(), b"netcdf-fixture")

    def test_rejects_parent_directory_traversal(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            downloads = root / "downloads"
            downloads.mkdir()
            with zipfile.ZipFile(downloads / "unsafe.zip", "w") as archive:
                archive.writestr("../outside.txt", b"must-not-escape")
            with self.assertRaisesRegex(RuntimeError, "Unsafe path"):
                safe_extract_archives(downloads, root / "netcdf")
            self.assertFalse((root / "outside.txt").exists())


if __name__ == "__main__":
    unittest.main()
