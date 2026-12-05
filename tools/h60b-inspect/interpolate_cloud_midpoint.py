#!/usr/bin/env python3
"""Motion-compensated midpoint for two co-registered cloud overlay PNG tiles.

Uses bidirectional dense optical flow to move cloud features to the temporal
midpoint. RGBA is warped in premultiplied-alpha space to avoid colour fringes.
"""
from __future__ import annotations

import argparse
from pathlib import Path

import cv2
import numpy as np
from PIL import Image


def read_rgba(path: Path) -> np.ndarray:
    image = cv2.imread(str(path), cv2.IMREAD_UNCHANGED)
    if image is None:
        raise ValueError(f"Could not read image: {path}")
    if image.ndim == 2:
        image = cv2.cvtColor(image, cv2.COLOR_GRAY2BGRA)
    elif image.shape[2] == 3:
        image = cv2.cvtColor(image, cv2.COLOR_BGR2BGRA)
    elif image.shape[2] != 4:
        raise ValueError(f"Unsupported image channels in {path}")
    return cv2.cvtColor(image, cv2.COLOR_BGRA2RGBA)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("earlier", type=Path)
    parser.add_argument("later", type=Path)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--fraction", type=float, default=0.5)
    args = parser.parse_args()
    if not 0.0 < args.fraction < 1.0:
        parser.error("--fraction must be strictly between 0 and 1")

    a, b = read_rgba(args.earlier), read_rgba(args.later)
    if a.shape != b.shape:
        raise ValueError("Cloud endpoint tiles must have identical dimensions")
    gray_a = cv2.cvtColor(a[:, :, :3], cv2.COLOR_RGB2GRAY)
    gray_b = cv2.cvtColor(b[:, :, :3], cv2.COLOR_RGB2GRAY)
    flow_a = cv2.calcOpticalFlowFarneback(
        gray_a, gray_b, None, 0.5, 4, 21, 4, 7, 1.5, 0
    )
    flow_b = cv2.calcOpticalFlowFarneback(
        gray_b, gray_a, None, 0.5, 4, 21, 4, 7, 1.5, 0
    )
    height, width = gray_a.shape
    xx, yy = np.meshgrid(np.arange(width, dtype=np.float32),
                         np.arange(height, dtype=np.float32))
    map_a = (xx + flow_a[:, :, 0] * args.fraction,
             yy + flow_a[:, :, 1] * args.fraction)
    map_b = (xx + flow_b[:, :, 0] * (1.0 - args.fraction),
             yy + flow_b[:, :, 1] * (1.0 - args.fraction))

    def warp(image: np.ndarray, maps: tuple[np.ndarray, np.ndarray]) -> np.ndarray:
        rgba = image.astype(np.float32) / 255.0
        alpha = rgba[:, :, 3:4]
        premultiplied = np.concatenate((rgba[:, :, :3] * alpha, alpha), axis=2)
        moved = cv2.remap(premultiplied, maps[0], maps[1], cv2.INTER_LINEAR,
                          borderMode=cv2.BORDER_CONSTANT, borderValue=0)
        moved_alpha = np.clip(moved[:, :, 3:4], 0.0, 1.0)
        rgb = np.divide(moved[:, :, :3], moved_alpha,
                        out=np.zeros_like(moved[:, :, :3]), where=moved_alpha > 1e-6)
        return np.concatenate((rgb, moved_alpha), axis=2)

    moved_a, moved_b = warp(a, map_a), warp(b, map_b)
    midpoint = (moved_a * (1.0 - args.fraction) + moved_b * args.fraction)
    alpha = np.clip(midpoint[:, :, 3:4], 0.0, 1.0)
    rgb = np.divide(midpoint[:, :, :3], alpha,
                    out=np.zeros_like(midpoint[:, :, :3]), where=alpha > 1e-6)
    output = np.concatenate((rgb, alpha), axis=2)
    output = np.clip(np.rint(output * 255.0), 0, 255).astype(np.uint8)
    args.out.parent.mkdir(parents=True, exist_ok=True)
    bgra = cv2.cvtColor(output, cv2.COLOR_RGBA2BGRA)
    if not cv2.imwrite(str(args.out), bgra):
        raise RuntimeError(f"Could not write midpoint tile: {args.out}")
    print(f"Created motion-interpolated cloud midpoint: {args.out}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
