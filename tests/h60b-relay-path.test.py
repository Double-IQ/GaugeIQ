#!/usr/bin/env python3
from __future__ import annotations

import ftplib
import importlib.util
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


def main() -> None:
    assert module.MAX_FRAMES == 21, (
        "The H60B relay must publish 21 source observations to cover "
        "the 21 quarter-hour candidates checked by cPanel."
    )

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

    print("PASS: 21-frame relay coverage and full-root, chrooted-root, and denied FTP directory handling.")


if __name__ == "__main__":
    main()
