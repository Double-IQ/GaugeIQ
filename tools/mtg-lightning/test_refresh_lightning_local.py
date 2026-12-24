#!/usr/bin/env python3
"""Isolated tests for safe MTG-LI product archive extraction."""
from __future__ import annotations

import tempfile
import unittest
import zipfile
from pathlib import Path

from refresh_lightning_local import safe_extract_archives


class LightningArchiveTests(unittest.TestCase):
    def test_skips_repeated_catalogue_metadata_across_products(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            downloads = root / "downloads"
            downloads.mkdir()
            for index in range(1, 10):
                with zipfile.ZipFile(downloads / f"product-{index}.zip", "w") as archive:
                    archive.writestr("manifest.xml", b"shared-catalogue-manifest")
                    archive.writestr("EOPMetadata.xml", f"metadata-{index}".encode())
                    archive.writestr(f"BODY/chunk-{index}-BODY.nc", f"netcdf-{index}".encode())
            output = root / "netcdf"
            self.assertEqual(safe_extract_archives(downloads, output), 9)
            for index in range(1, 10):
                self.assertEqual(
                    (output / "BODY" / f"chunk-{index}-BODY.nc").read_bytes(),
                    f"netcdf-{index}".encode(),
                )
            self.assertFalse((output / "EOPMetadata.xml").exists())
            self.assertFalse((output / "manifest.xml").exists())

    def test_rejects_parent_directory_traversal(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            downloads = root / "downloads"
            downloads.mkdir()
            with zipfile.ZipFile(downloads / "unsafe.zip", "w") as archive:
                archive.writestr("../outside.txt", b"must-not-escape")
            with self.assertRaisesRegex(RuntimeError, "Unsafe archive entry"):
                safe_extract_archives(downloads, root / "netcdf")
            self.assertFalse((root / "outside.txt").exists())


if __name__ == "__main__":
    unittest.main()
