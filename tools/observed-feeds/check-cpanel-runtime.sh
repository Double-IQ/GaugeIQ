#!/usr/bin/env bash
# Read-only capability check for the cPanel observed-feed migration.
# It creates only the temporary files used by the existing native decoder smoke test.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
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
  printf 'glibc: %s\n' "$(getconf GNU_LIBC_VERSION 2>/dev/null || echo unavailable)"
else
  warn "getconf is unavailable; glibc version cannot be identified."
fi

printf '\n[Native MTG-LI decoder]\n'
NATIVE="$ROOT/tools/mtg-lightning/native/linux-x86_64"
if [ -x "$NATIVE/bin/decode_lightning" ]; then
  ok "Bundled x86_64 lightning decoder exists and is executable."
  if [ -f "$NATIVE/verify-runtime.sh" ]; then
    if /bin/bash "$NATIVE/verify-runtime.sh"; then
      ok "Bundled native decoder smoke test passed."
    else
      fail "Bundled native decoder smoke test failed; see output above."
    fi
  else
    warn "Native decoder verification script is missing."
  fi
else
  fail "Bundled x86_64 native lightning decoder is missing or not executable."
fi

printf '\n[Python runtime and packages]\n'
PYTHON=""
for candidate in "${GAUGEIQ_PYTHON_BIN:-}" python3 python; do
  [ -n "$candidate" ] || continue
  if command -v "$candidate" >/dev/null 2>&1; then
    PYTHON="$(command -v "$candidate")"
    break
  fi
done
if [ -n "$PYTHON" ]; then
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
  if "$PYTHON" -m pip --version >/dev/null 2>&1; then
    ok "Python pip is available."
  else
    warn "Python pip is unavailable for this interpreter."
  fi
else
  fail "No python3/python interpreter was found in the cron PATH."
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

printf '\n[GaugeIQ storage]\n'
if [ -d "$ROOT/storage" ] && [ -w "$ROOT/storage" ]; then
  ok "GaugeIQ storage directory exists and is writable."
else
  fail "GaugeIQ storage directory is missing or not writable."
fi
if command -v df >/dev/null 2>&1; then
  df -h "$ROOT" 2>/dev/null | tail -n 1
fi

printf '\n[Credential configuration]\n'
for name in HSAF_FTP_USER HSAF_FTP_PASSWORD EUMDAC_USER EUMDAC_PW; do
  if printenv "$name" >/dev/null 2>&1; then
    ok "$name is present in this cron environment (value intentionally hidden)."
  else
    warn "$name is not exported in this cron environment (value not inspected elsewhere)."
  fi
done

printf '\n[Summary]\n'
printf 'PASS=%s CHECK=%s FAIL=%s\n' "$PASS" "$WARN" "$FAIL"
printf 'This check does not download products, decode live feeds, alter cache data, or change production APIs.\n'
[ "$FAIL" -eq 0 ]
