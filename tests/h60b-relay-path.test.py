#!/usr/bin/env python3
from __future__ import annotations

import ftplib
import importlib.util
from datetime import datetime, timezone
from pathlib import Path

script = Path(__file__).resolve().parents[1] / "tools" / "h60b-relay" / "publish_h60b_source.py"
spec = importlib.util.spec_from_file_location("h60b_relay", script)
module = importlib.util.module_from_spec(spec)
assert spec and spec.loader
spec.loader.exec_module(module)


class FakeFTP:
    def __init__(self, start: str, accepted: set[str]):
        self.start = start
        self.accepted = accepted
        self.current = start

    def pwd(self) -> str:
        return self.current

    def cwd(self, path: str) -> None:
        if path not in self.accepted:
            raise ftplib.error_perm("550 Failed to change directory.")
        self.current = path


def stamp(value: str) -> str:
    return "h60_" + value.replace("-", "").replace(":", "") + "_fdk.nc.gz"


def main() -> None:
    assert module.ARCHIVE_WINDOW_HOURS == 12

    # The cPanel search window is 21 quarter-hour candidates over five hours.
    # All H-SAF observations in that window remain available even when the
    # latest source product is delayed relative to the cloud-frame schedule.
    anchor = datetime(2026, 12, 24, 18, 15, tzinfo=timezone.utc)
    candidate_window = [
        stamp(f"2026-12-24T{hour:02d}:{minute:02d}")
        for hour, minute in (
            [(17, 15), (17, 30), (17, 45), (18, 0), (18, 15)]
        )
    ]
    recent = [stamp(f"2026-12-24T{hour:02d}:{minute:02d}") for hour, minute in
              [(6, 15), (12, 0), (17, 15), (17, 30), (17, 45), (18, 0), (18, 15)]]
    selected = module.select_recent_sources(recent, anchor)
    assert set(candidate_window).issubset(set(selected))
    assert stamp("2026-12-24T06:00") not in selected
    assert len(selected) > 4, "Archive coverage must not be capped at four observations."

    # Selection is based on elapsed observation time, not a fixed frame count.
    irregular = [
        stamp("2026-12-24T06:15"),
        stamp("2026-12-24T08:45"),
        stamp("2026-12-24T11:30"),
        stamp("2026-12-24T17:15"),
        stamp("2026-12-24T18:15"),
    ]
    assert module.select_recent_sources(irregular, anchor) == irregular[1:]

    full_root = FakeFTP("/", {"/products/h60/h60_cur_mon_data"})
    assert module.enter_h60b_directory(full_root) == "/products/h60/h60_cur_mon_data"

    chrooted = FakeFTP("/products", {"/h60/h60_cur_mon_data"})
    assert module.enter_h60b_directory(chrooted) == "/h60/h60_cur_mon_data"

    denied = FakeFTP("/", set())
    try:
        module.enter_h60b_directory(denied)
    except RuntimeError as error:
        message = str(error)
        assert "login succeeded" in message
        assert "from '/'" in message
        assert "550 Failed to change directory" in message
    else:
        raise AssertionError("Inaccessible H60B directory was accepted")

    print("PASS: time-window archive coverage, variable source cadence, and FTP directory resolution.")


if __name__ == "__main__":
    main()
