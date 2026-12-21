#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/h60b-refresh.lock"

if [[ ! -r "$ENV_FILE" ]]; then
  echo "H60B refresh stopped: private config/observed-feeds.env is missing or unreadable." >&2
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
# Default to an isolated staging tree: writing into the PHP cache would make
# the existing prefetch consumer use local H60B immediately, even before the
# explicit local-only switch is enabled. Live publication is opt-in.
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-staging}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/h60b" ;;
  live) OUT="$CACHE_ROOT/eumetsat/native/observations" ;;
  *) echo "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." >&2; exit 2 ;;
esac
PYTHON="${GAUGEIQ_PYTHON:-python3}"
: "${HSAF_FTP_USER:?HSAF_FTP_USER is missing from the private observed-feed environment}"
: "${HSAF_FTP_PASSWORD:?HSAF_FTP_PASSWORD is missing from the private observed-feed environment}"
command -v "$PYTHON" >/dev/null 2>&1 || { echo "Configured Python interpreter is unavailable." >&2; exit 2; }
PYTHON="$(command -v "$PYTHON")"
# Keep helper executables from the selected virtualenv available to child tools.
PATH="$(dirname "$PYTHON"):$PATH"
export PATH

mkdir -p "$ROOT/storage/locks"
if ! command -v flock >/dev/null 2>&1; then
  echo "H60B refresh stopped: the flock utility is required for crash-safe locking." >&2
  exit 2
fi

echo "H60B target: $TARGET ($OUT)"
# Kernel-managed locks are released automatically after process termination.
if flock -n -E 200 "$LOCK_FILE" "$PYTHON" "$ROOT/tools/h60b-inspect/refresh_h60b_local.py" --out "$OUT" --threshold 0.2 --keep 20; then
  exit 0
else
  STATUS=$?
  if [[ "$STATUS" -eq 200 ]]; then
    echo "H60B refresh skipped: another local refresh is already running."
    exit 0
  fi
  exit "$STATUS"
fi
