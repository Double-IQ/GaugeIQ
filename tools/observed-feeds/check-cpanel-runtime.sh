#!/usr/bin/env bash
# Read-only capability check for the cPanel observed-feed runtime.
# It does not download products, alter caches, or invoke the MTG-LI native decoder.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
# Match the cron workers' private configuration so the diagnostic tests the
# same selected interpreter. Values are never printed.
if [ -r "$ENV_FILE" ]; then
  set -a
  # shellcheck disable=SC1090
  source "$ENV_FILE"
  set +a
fi
PASS=0
WARN=0
FAIL=0

ok()   { printf 'PASS  %s\n' "$*"; PASS=$((PASS + 1)); }
warn() { printf 'CHECK %s\n' "$*"; WARN=$((WARN + 1)); }
fail() { printf 'FAIL  %s\n' "$*"; FAIL=$((FAIL + 1)); }

printf 'GaugeIQ observed-feed cPanel runtime check\n'
printf 'Repository: %s\n' "$ROOT"
printf 'UTC: %s\n' "$(date -u +'%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || echo unavailable)"
printf 'Architecture: %s\n' "$(uname -m 2>/dev/null || echo unavailable)"
printf 'Kernel: %s\n' "$(uname -srm 2>/dev/null || echo unavailable)"

if command -v getconf >/dev/null 2>&1; then
  GLIBC_INFO="$(getconf GNU_LIBC_VERSION 2>/dev/null || true)"
  printf 'glibc: %s\n' "${GLIBC_INFO:-unavailable}"
  GLIBC_VERSION="${GLIBC_INFO#* }"
  if [[ "$GLIBC_VERSION" =~ ^([0-9]+)\.([0-9]+) ]]; then
    GLIBC_MAJOR="${BASH_REMATCH[1]}"
    GLIBC_MINOR="${BASH_REMATCH[2]}"
    if (( GLIBC_MAJOR > 2 || (GLIBC_MAJOR == 2 && GLIBC_MINOR >= 28) )); then
      ok "Host glibc meets the native MTG-LI decoder minimum (2.28)."
    else
      fail "Host glibc $GLIBC_VERSION is older than the native MTG-LI decoder minimum (2.28)."
    fi
  else
    fail "Could not parse the host glibc version; native decoder compatibility cannot be established."
  fi
else
  fail "getconf is unavailable; native decoder glibc compatibility cannot be established."
fi
printf '\n[MTG-LI native decoder runtime]\n'
DECODER="$ROOT/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning"
NATIVE_LIB="$ROOT/tools/mtg-lightning/native/linux-x86_64/lib"
MACHINE="$(uname -m 2>/dev/null || echo unavailable)"
if [ "$MACHINE" = "x86_64" ]; then
  ok "Host architecture matches the packaged x86_64 MTG-LI decoder."
else
  fail "Packaged MTG-LI decoder requires x86_64; host reports $MACHINE."
fi
if [ -x "$DECODER" ]; then
  ok "Packaged MTG-LI native decoder exists and is executable."
  if command -v ldd >/dev/null 2>&1; then
    if LDD_OUTPUT="$(LD_LIBRARY_PATH="$NATIVE_LIB${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" ldd "$DECODER" 2>&1)"; then
      printf '%s\n' "$LDD_OUTPUT"
      if printf '%s\n' "$LDD_OUTPUT" | grep -q "not found"; then
        fail "One or more MTG-LI native decoder shared libraries are missing."
      elif printf '%s\n' "$LDD_OUTPUT" | grep -qi "not a dynamic executable"; then
        warn "Native decoder is not dynamically linked; shared-library inspection was not applicable."
      else
        ok "MTG-LI native decoder shared-library dependencies resolve."
      fi
    else
      printf '%s\n' "$LDD_OUTPUT"
      fail "Could not inspect MTG-LI native decoder shared-library dependencies."
    fi
  else
    warn "ldd is unavailable; native decoder shared-library compatibility cannot be inspected."
  fi
else
  fail "Packaged MTG-LI native decoder is missing or not executable."
fi

printf '\n[Python runtime and packages]\n'
PYTHON=""
for candidate in "${GAUGEIQ_PYTHON:-${GAUGEIQ_PYTHON_BIN:-}}" python3 python; do
  [ -n "$candidate" ] || continue
  if command -v "$candidate" >/dev/null 2>&1; then
    PYTHON="$(command -v "$candidate")"
    break
  fi
done
if [ -n "$PYTHON" ]; then
  # Match the cron workers: console scripts installed in the selected
  # interpreter's virtualenv must be discoverable for EUMDAC acquisition.
  PATH="$(dirname "$PYTHON"):$PATH"
  export PATH
  ok "Python interpreter found: $PYTHON"
  "$PYTHON" --version 2>&1
  "$PYTHON" - <<'PY'
import importlib.util
import sys
print("Python executable:", sys.executable)
for name in ("numpy", "netCDF4", "pyproj", "eumdac"):
    try:
        available = importlib.util.find_spec(name) is not None
    except (ImportError, ValueError):
        available = False
    print(("PASS  " if available else "MISS  ") + "Python module: " + name)
PY
  if "$PYTHON" -c 'import numpy, netCDF4, pyproj' >/dev/null 2>&1; then
    ok "H60B decoder Python dependencies (numpy, netCDF4, pyproj) are importable."
  else
    warn "One or more H60B Python dependencies are missing."
  fi
  if "$PYTHON" -c 'import eumdac' >/dev/null 2>&1; then
    ok "EUMDAC Python client is importable."
  else
    warn "EUMDAC Python client is not installed."
  fi
  if command -v eumdac >/dev/null 2>&1; then
    ok "EUMDAC command-line client is available beside the selected Python interpreter or in PATH."
  else
    warn "EUMDAC command-line client is not available beside the selected Python interpreter or in PATH."
  fi
  if "$PYTHON" -m pip --version >/dev/null 2>&1; then
    ok "Python pip is available."
  else
    warn "Python pip is unavailable for this interpreter."
  fi
else
  fail "No configured Python interpreter or python3/python executable was found in the cron PATH."
fi

printf '\n[PHP CLI runtime]\n'
PHP_BIN="${GAUGEIQ_PHP_BIN:-}"
if [ -z "$PHP_BIN" ]; then
  for candidate in /opt/cpanel/ea-php84/root/usr/bin/php /usr/local/bin/php /usr/bin/php; do
    if [ -x "$candidate" ]; then PHP_BIN="$candidate"; break; fi
  done
fi
if [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ]; then
  ok "PHP CLI found: $PHP_BIN"
  "$PHP_BIN" -r '
    echo "PHP version: ", PHP_VERSION, PHP_EOL;
    foreach (["curl", "ftp", "zlib", "openssl", "gd", "pdo_sqlite"] as $ext) {
      echo (extension_loaded($ext) ? "PASS  " : "MISS  "), "PHP extension: ", $ext, PHP_EOL;
    }
    $disabled = array_filter(array_map("trim", explode(",", (string) ini_get("disable_functions"))));
    echo "Disabled process functions: ", $disabled ? implode(",", $disabled) : "(none reported)", PHP_EOL;
  ' 2>&1
else
  warn "PHP CLI was not found in standard cPanel locations."
fi

printf '\n[GaugeIQ storage and worker locking]\n'
if [ -d "$ROOT/storage" ] && [ -w "$ROOT/storage" ]; then
  ok "GaugeIQ storage directory exists and is writable."
else
  fail "GaugeIQ storage directory is missing or not writable."
fi
if command -v df >/dev/null 2>&1; then
  df -h "$ROOT" 2>/dev/null | tail -n 1
fi
if command -v flock >/dev/null 2>&1; then
  ok "flock is available for crash-safe worker locking."
else
  fail "flock is unavailable; observed-feed workers will refuse to run without crash-safe locking."
fi
CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
case "$CACHE_ROOT" in
  /*) ok "Observed-feed cache root is absolute: $CACHE_ROOT" ;;
  *) fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path." ;;
esac

printf '\n[Private observed-feed environment]\n'
if [ -r "$ENV_FILE" ]; then
  ok "Private config/observed-feeds.env exists and is readable."
  if command -v stat >/dev/null 2>&1; then
    MODE="$(stat -c '%a' "$ENV_FILE" 2>/dev/null || true)"
    if [ -n "$MODE" ]; then
      printf 'Environment file permissions: %s\n' "$MODE"
      case "$MODE" in
        600|400|640|440) ok "Private environment file permissions are restrictive." ;;
        *) warn "Review environment file permissions; 600 is recommended." ;;
      esac
    fi
  fi
else
  warn "Private config/observed-feeds.env is missing or unreadable."
fi
for name in HSAF_FTP_USER HSAF_FTP_PASSWORD EUMDAC_USER EUMDAC_PW; do
  if printenv "$name" >/dev/null 2>&1 || {
    [ -r "$ENV_FILE" ] && grep -Eq "^[[:space:]]*(export[[:space:]]+)?${name}=" "$ENV_FILE"
  }; then
    ok "$name is configured (value intentionally hidden)."
  else
    warn "$name is not configured in the private file or current process environment."
  fi
done

printf '\n[Summary]\n'
printf 'PASS=%s CHECK=%s FAIL=%s\n' "$PASS" "$WARN" "$FAIL"
printf 'This check does not download products, decode live feeds, alter cache data, or change production APIs.\n'
[ "$FAIL" -eq 0 ]
