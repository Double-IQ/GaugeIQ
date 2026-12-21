#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/lightning-refresh.lock"

if [[ ! -r "$ENV_FILE" ]]; then
  echo "MTG-LI refresh stopped: private config/observed-feeds.env is missing or unreadable." >&2
  exit 2
fi
# Export the private assignments to the Python/EUMDAC child process.
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
if [[ "$CACHE_ROOT" != /* ]]; then
  echo "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path." >&2
  exit 2
fi
# Default to staging so a validation run cannot make the public API consume
# local data merely because its existing cache is fresh.
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-staging}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/lightning" ;;
  live) OUT="$CACHE_ROOT/lightning" ;;
  *) echo "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." >&2; exit 2 ;;
esac
PYTHON="${GAUGEIQ_PYTHON:-python3}"
: "${EUMDAC_USER:?EUMDAC_USER is missing from the private observed-feed environment}"
: "${EUMDAC_PW:?EUMDAC_PW is missing from the private observed-feed environment}"
command -v "$PYTHON" >/dev/null 2>&1 || { echo "Configured Python interpreter is unavailable." >&2; exit 2; }
PYTHON="$(command -v "$PYTHON")"
# A virtualenv's EUMDAC console script is installed beside its Python binary.
# Put that directory first so the worker invokes the matching EUMDAC install.
PATH="$(dirname "$PYTHON"):$PATH"
export PATH
command -v eumdac >/dev/null 2>&1 || { echo "EUMDAC CLI is unavailable beside the configured Python interpreter or in PATH." >&2; exit 2; }

mkdir -p "$ROOT/storage/locks"
if ! command -v flock >/dev/null 2>&1; then
  echo "MTG-LI refresh stopped: the flock utility is required for crash-safe locking." >&2
  exit 2
fi

echo "MTG-LI target: $TARGET ($OUT)"
# Kernel-managed locks are released automatically after process termination.
if flock -n -E 200 "$LOCK_FILE" "$PYTHON" "$ROOT/tools/mtg-lightning/refresh_lightning_local.py" --out "$OUT" --lookback-minutes 40 --limit 6; then
  exit 0
else
  STATUS=$?
  if [[ "$STATUS" -eq 200 ]]; then
    echo "MTG-LI refresh skipped: another local refresh is already running."
    exit 0
  fi
  exit "$STATUS"
fi
