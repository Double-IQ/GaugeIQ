#!/usr/bin/env bash
# Read-only capability check for the Python-free native observed-feed runtime.
# It does not download products, alter caches, or invoke live decoders.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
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

check_binary() {
  local label="$1" binary="$2" library_path="$3" output
  if [ ! -x "$binary" ]; then
    fail "$label is missing or not executable: $binary"
    return
  fi
  ok "$label exists and is executable."
  if ! command -v ldd >/dev/null 2>&1; then
    warn "ldd is unavailable; $label shared-library resolution was not inspected."
    return
  fi
  output="$(LD_LIBRARY_PATH="$library_path${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" ldd "$binary" 2>&1 || true)"
  if printf '%s\n' "$output" | grep -q 'not found'; then
    printf '%s\n' "$output"
    fail "$label has unresolved shared-library dependencies."
  elif printf '%s\n' "$output" | grep -qi 'not a dynamic executable'; then
    warn "$label is not dynamically linked; shared-library inspection was not applicable."
  else
    ok "$label shared-library dependencies resolve."
  fi
}

printf 'GaugeIQ native observed-feed cPanel runtime check\n'
printf 'Repository: %s\n' "$ROOT"
printf 'UTC: %s\n' "$(date -u +'%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || echo unavailable)"
MACHINE="$(uname -m 2>/dev/null || echo unavailable)"
printf 'Architecture: %s\n' "$MACHINE"
printf 'Kernel: %s\n' "$(uname -srm 2>/dev/null || echo unavailable)"
if [ "$MACHINE" = "x86_64" ]; then
  ok "Host architecture matches the bundled native Linux x86_64 runtimes."
else
  fail "Bundled native runtimes require x86_64; host reports $MACHINE."
fi

if command -v getconf >/dev/null 2>&1; then
  GLIBC_INFO="$(getconf GNU_LIBC_VERSION 2>/dev/null || true)"
  printf 'glibc: %s\n' "${GLIBC_INFO:-unavailable}"
  GLIBC_VERSION="${GLIBC_INFO#* }"
  if [[ "$GLIBC_VERSION" =~ ^([0-9]+)\.([0-9]+) ]]; then
    GLIBC_MAJOR="${BASH_REMATCH[1]}"
    GLIBC_MINOR="${BASH_REMATCH[2]}"
    if (( GLIBC_MAJOR > 2 || (GLIBC_MAJOR == 2 && GLIBC_MINOR >= 28) )); then
      ok "Host glibc meets the native runtime minimum (2.28)."
    else
      fail "Host glibc $GLIBC_VERSION is older than the native runtime minimum (2.28)."
    fi
  else
    fail "Could not parse host glibc; native runtime compatibility cannot be established."
  fi
else
  fail "getconf is unavailable; native runtime glibc compatibility cannot be established."
fi

printf '\n[Native executables]\n'
H60B_BIN="$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
H60B_LIB="$ROOT/tools/h60b-inspect/native/linux-x86_64/lib"
LIGHTNING_BIN="$ROOT/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning"
LIGHTNING_LIB="$ROOT/tools/mtg-lightning/native/linux-x86_64/lib"
EUMDAC_ROOT="$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac"
EUMDAC_BIN="$EUMDAC_ROOT/eumdac"

check_binary "Native H60B NetCDF/PROJ decoder" "$H60B_BIN" "$H60B_LIB"
if [ -s "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data/proj.db" ]; then
  ok "Bundled PROJ datum database is present for offline geolocation."
else
  fail "Bundled PROJ datum database is missing."
fi
check_binary "Native MTG-LI lightning decoder" "$LIGHTNING_BIN" "$LIGHTNING_LIB"
if [ ! -f "$EUMDAC_BIN" ]; then
  fail "Official EUMDAC 4 standalone Linux client is absent: $EUMDAC_BIN"
elif [ ! -x "$EUMDAC_BIN" ]; then
  fail "Official EUMDAC 4 standalone Linux client is present but lacks execute permission: $EUMDAC_BIN (expected mode 755)."
else
  check_binary "Official EUMDAC 4 standalone client" "$EUMDAC_BIN" "$(dirname "$EUMDAC_BIN")"
  if "$EUMDAC_BIN" --help >/dev/null 2>&1; then
    ok "EUMDAC standalone client starts successfully without product access."
  else
    fail "EUMDAC standalone client could not start."
  fi
fi

printf '\n[Host acquisition tools]\n'
if command -v curl >/dev/null 2>&1; then
  ok "curl is available for authenticated H-SAF FTP acquisition."
  if curl --version 2>/dev/null | grep -Eqi 'Protocols:.*(^|[[:space:]])ftp([[:space:]]|$)'; then
    ok "curl includes FTP protocol support."
  else
    fail "curl was built without FTP protocol support."
  fi
  if curl --help all 2>/dev/null | grep -q -- '--netrc-file'; then
    ok "curl supports private netrc authentication files."
  else
    fail "curl does not support --netrc-file, required to avoid exposing FTP passwords in process arguments."
  fi
else
  fail "curl is unavailable; H60B FTP acquisition cannot run."
fi
if command -v flock >/dev/null 2>&1; then
  ok "flock is available for crash-safe worker locking."
else
  fail "flock is unavailable; native workers refuse to run without crash-safe locking."
fi
if date -u -d '40 minutes ago' '+%Y-%m-%dT%H:%M:%S' >/dev/null 2>&1; then
  ok "GNU date supports UTC lookback calculations."
else
  fail "GNU date lookback support is unavailable."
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
    foreach (["zip", "json", "zlib"] as $ext) {
      echo (extension_loaded($ext) ? "PASS  " : "MISS  "), "PHP extension: ", $ext, PHP_EOL;
    }
    if (class_exists("ZipArchive")) { echo "PASS  PHP ZipArchive class is available.", PHP_EOL; }
    else { echo "MISS  PHP ZipArchive class is unavailable.", PHP_EOL; }
  ' 2>&1
  if "$PHP_BIN" -r 'exit(class_exists("ZipArchive") ? 0 : 1);'; then
    ok "PHP ZipArchive is ready for safe MTG-LI product extraction."
  else
    fail "PHP ZipArchive is required for safe MTG-LI product extraction."
  fi
  if "$PHP_BIN" -r 'exit(extension_loaded("zlib") ? 0 : 1);'; then
    ok "PHP zlib is ready for H60B archive verification."
  else
    fail "PHP zlib is required for H60B archive verification."
  fi
  if "$PHP_BIN" -r 'exit(function_exists("proc_open") ? 0 : 1);'; then
    ok "PHP proc_open is available for invoking native workers from existing cPanel cron jobs."
  else
    fail "PHP proc_open is disabled; existing cPanel cron jobs cannot launch the native observed-feed workers."
  fi
else
  fail "PHP CLI was not found; native MTG-LI validation/publication cannot run."
fi

printf '\n[GaugeIQ storage and cache]\n'
if [ -d "$ROOT/storage" ] && [ -w "$ROOT/storage" ]; then
  ok "GaugeIQ storage directory exists and is writable."
else
  fail "GaugeIQ storage directory is missing or not writable."
fi
if command -v df >/dev/null 2>&1; then
  df -h "$ROOT" 2>/dev/null | tail -n 1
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
