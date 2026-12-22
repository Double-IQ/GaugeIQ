#!/usr/bin/env python3
"""Unit tests for the cPanel-local H60B publisher's atomic file contract."""
from __future__ import annotations

import gzip
import struct
import tempfile
import unittest
from pathlib import Path

from refresh_h60b_local import atomic_copy, validate_grid


class LocalH60BPublisherTests(unittest.TestCase):
    def test_valid_grid_header_and_record_count(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / "observation.h60b.gz"
            with gzip.open(path, "wb") as stream:
                stream.write(b"GIQH60B1")
                stream.write(struct.pack("<QI", 1_800_000_000, 2))
                stream.write(b"\0" * 32)
            self.assertEqual(validate_grid(path, 1_800_000_000), 2)

    def test_rejects_timestamp_mismatch(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / "observation.h60b.gz"
            with gzip.open(path, "wb") as stream:
                stream.write(b"GIQH60B1")
                stream.write(struct.pack("<QI", 1_800_000_000, 0))
            with self.assertRaisesRegex(RuntimeError, "timestamp"):
                validate_grid(path, 1_800_000_001)

    def test_rejects_truncated_record_payload(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / "observation.h60b.gz"
            with gzip.open(path, "wb") as stream:
                stream.write(b"GIQH60B1")
                stream.write(struct.pack("<QI", 1_800_000_000, 1))
                stream.write(b"\0" * 8)
            with self.assertRaisesRegex(RuntimeError, "record count"):
                validate_grid(path, 1_800_000_000)

    def test_atomic_copy_replaces_destination_with_complete_file(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = root / "source"
            destination = root / "nested" / "published"
            source.write_bytes(b"validated-observation")
            atomic_copy(source, destination)
            self.assertEqual(destination.read_bytes(), source.read_bytes())
            self.assertEqual(list(destination.parent.glob("*.tmp.*")), [])


if __name__ == "__main__":
    unittest.main()
