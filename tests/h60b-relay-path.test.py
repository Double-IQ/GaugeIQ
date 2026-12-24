#!/usr/bin/env python3
from __future__ import annotations

import ftplib
import importlib.util
from datetime import datetime, timedelta, timezone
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


def stamp(value: datetime) -> str:
    return "h60_" + value.strftime("%Y%m%d_%H%M") + "_fdk.nc.gz"


def main() -> None:
    assert module.ARCHIVE_WINDOW_HOURS == 5

    # Four hourly cloud frames with +/-60-minute matching produce 21
    # quarter-hour candidates across a five-hour inclusive range.
    anchor = datetime(2026, 12, 24, 18, 15, tzinfo=timezone.utc)
    first_candidate = datetime(2026, 12, 24, 17, 15, tzinfo=timezone.utc)
    candidate_window = [stamp(first_candidate + timedelta(minutes=15 * i)) for i in range(21)]
    assert len(candidate_window) == 21

    # At 22:15 UTC, H-SAF's newest listed observation is 18:15 UTC (4h lag).
    # Retention is measured from 18:15, so the lag is not added a second time.
    wall_clock = anchor + timedelta(hours=4)
    assert wall_clock - anchor == timedelta(hours=4)
    available_candidates = candidate_window[:5]
    recent = [
        stamp(datetime(2026, 12, 24, 6, 15, tzinfo=timezone.utc)),
        stamp(datetime(2026, 12, 24, 12, 0, tzinfo=timezone.utc)),
        *available_candidates,
    ]
    selected = module.select_recent_sources(recent, anchor)
    assert set(available_candidates).issubset(set(selected))
    assert stamp(datetime(2026, 12, 24, 6, 0, tzinfo=timezone.utc)) not in selected
    assert len(selected) > 4, "Archive coverage must not be capped at four observations."

    # Five hours exactly covers the inclusive matching span; source cadence
    # may be irregular and is not assumed to be quarter-hourly.
    irregular = [
        stamp(datetime(2026, 12, 24, 13, 0, tzinfo=timezone.utc)),
        stamp(datetime(2026, 12, 24, 13, 30, tzinfo=timezone.utc)),
        stamp(datetime(2026, 12, 24, 14, 45, tzinfo=timezone.utc)),
        stamp(datetime(2026, 12, 24, 17, 15, tzinfo=timezone.utc)),
        stamp(datetime(2026, 12, 24, 18, 15, tzinfo=timezone.utc)),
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

    print("PASS: 21-candidate coverage, rolling time-window selection, and FTP directory resolution.")


if __name__ == "__main__":
    main()
