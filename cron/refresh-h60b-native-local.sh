#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOG_DIR="$ROOT/storage/logs"
LOG_FILE="$LOG_DIR/h60b-native-refresh.log"
mkdir -p "$LOG_DIR"
# Keep H-SAF worker diagnostics available in the private diagnostics page.
exec > >(tee -a "$LOG_FILE") 2>&1
printf "\n[%s] H-SAF H60B native refresh started.\n" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/h60b-refresh.lock"
NATIVE="$ROOT/tools/h60b-inspect/native/linux-x86_64"
DECODER="$NATIVE/bin/decode_h60b"
PROJ_LIB="$NATIVE/proj-data"
export PROJ_LIB PROJ_DATA="$PROJ_LIB"

fail() { echo "H60B native refresh failed: $*" >&2; exit 1; }
[[ -r "$ENV_FILE" ]] || fail "private config/observed-feeds.env is missing or unreadable."
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
[[ -f "$DECODER" ]] || fail "packaged native H60B decoder is absent: $DECODER. Install a GaugeIQ release that includes the native H60B runtime."
# cPanel Git checkouts and some archive extraction paths can lose executable
# mode bits. Restore the mode for the packaged binary when it is present.
if [[ ! -x "$DECODER" ]]; then
  chmod 0755 "$DECODER" 2>/dev/null || fail "packaged native H60B decoder is present but not executable, and its execute permission could not be restored: $DECODER"
fi
[[ -x "$DECODER" ]] || fail "packaged native H60B decoder is still not executable: $DECODER"
[[ -s "$PROJ_LIB/proj.db" ]] || fail "bundled PROJ datum database is missing."
command -v curl >/dev/null 2>&1 || fail "curl is required for HTTPS H60B source retrieval."
command -v flock >/dev/null 2>&1 || fail "flock is required for crash-safe worker locking."

PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || fail "PHP CLI is required to validate native H60B archives."
"$PHP_BIN" -r 'exit(extension_loaded("zlib") ? 0 : 1);' || fail "PHP zlib extension is required to validate native H60B archives."

CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
[[ "$CACHE_ROOT" = /* ]] || fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path."
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-live}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/h60b" ;;
  live) OUT="$CACHE_ROOT/eumetsat/native/observations" ;;
  *) fail "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." ;;
esac

mkdir -p "$ROOT/storage/locks" "$OUT"
exec 9>"$LOCK_FILE"
if flock -n -E 200 9; then :; else
  status=$?
  [[ "$status" -eq 200 ]] && { echo "H60B refresh skipped: another local refresh is already running."; exit 0; }
  exit "$status"
fi

WORK="$(mktemp -d "$ROOT/storage/.h60b-refresh.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

MANIFEST_URL="https://raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-source/manifest.json"
SOURCE_BASE="https://raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-source/observations"
MANIFEST="$WORK/manifest.json"
LISTING="$WORK/listing.txt"
echo "H60B source relay: retrieving manifest over HTTPS from GitHub."
curl --silent --show-error --fail --location --connect-timeout 15 --max-time 45 --retry 2 --retry-delay 3 "$MANIFEST_URL" -o "$MANIFEST" || fail "could not retrieve the published H60B source manifest over HTTPS."
SELECTOR="$ROOT/tools/h60b-relay/select_source_files.php"
[[ -f "$SELECTOR" ]] || fail "H60B source manifest selector is missing."
"$PHP_BIN" "$SELECTOR" "$MANIFEST" > "$LISTING" || fail "published H60B source manifest is invalid or contains no usable observations."
echo "H60B HTTPS source manifest validated; $(wc -l < "$LISTING" | tr -d ' ') source files available."
# Search every quarter-hour H60B candidate in the +/-60-minute window around
# each selected cloud frame. Cloud frame timestamps remain independently chosen.
IFS=',' read -r -a FRAME_TIMES <<< "${GAUGEIQ_H60B_CANDIDATE_TIMES:-}"
[[ "${#FRAME_TIMES[@]}" -ge 4 ]] || fail "H60B candidate timestamp list is missing or incomplete."
for frame_time in "${FRAME_TIMES[@]}"; do
  [[ "$frame_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:(00|15|30|45):00Z$ ]] || fail "invalid H60B candidate timestamp (expected :00, :15, :30 or :45 UTC): $frame_time"
done

# GitHub scheduled runs can overlap the cPanel :09/:39 refresh despite the
# nine-minute head start. If the manifest is older than ten minutes, wait
# once and fetch it again so a publication finishing during this run is seen.
manifest_epoch="$("$PHP_BIN" -r '$data=json_decode((string)file_get_contents($argv[1]), true); $time=is_array($data) ? strtotime((string)($data["generated_at"] ?? "")) : false; echo $time === false ? "" : (string)$time;' "$MANIFEST")"
now_epoch="$(date -u +%s)"
if [[ -z "$manifest_epoch" ]] || (( now_epoch - manifest_epoch > 600 )); then
  echo "H60B source manifest is stale; waiting 60 seconds for an in-progress relay publication, then retrying HTTPS retrieval."
  sleep 60
  RETRY_MANIFEST="$WORK/manifest.retry.json"
  RETRY_LISTING="$WORK/listing.retry.txt"
  if curl --silent --show-error --fail --location --connect-timeout 15 --max-time 45 --retry 2 --retry-delay 3 "$MANIFEST_URL" -o "$RETRY_MANIFEST" &&
     "$PHP_BIN" "$SELECTOR" "$RETRY_MANIFEST" > "$RETRY_LISTING"; then
    retry_epoch="$("$PHP_BIN" -r '$data=json_decode((string)file_get_contents($argv[1]), true); $time=is_array($data) ? strtotime((string)($data["generated_at"] ?? "")) : false; echo $time === false ? "" : (string)$time;' "$RETRY_MANIFEST")"
    if [[ -n "$retry_epoch" && ( -z "$manifest_epoch" || "$retry_epoch" -gt "$manifest_epoch" ) ]]; then
      mv "$RETRY_MANIFEST" "$MANIFEST"
      mv "$RETRY_LISTING" "$LISTING"
      echo "H60B source relay manifest advanced on retry; using refreshed publication generated at $(date -u -d "@$retry_epoch" +%Y-%m-%dT%H:%M:%SZ)."
    else
      echo "H60B source relay manifest did not advance on retry; retaining the previously validated manifest."
    fi
  else
    echo "H60B source manifest retry failed; retaining the previously validated manifest."
  fi
fi

VALIDATOR="$ROOT/tools/h60b-inspect/validate_native_grid.php"
[[ -f "$VALIDATOR" ]] || fail "H60B archive validator is missing."
matched=0
published=0
missing=0
failed=0
for frame_time in "${FRAME_TIMES[@]}"; do
  stamp="${frame_time:0:4}${frame_time:5:2}${frame_time:8:2}T${frame_time:11:2}${frame_time:14:2}Z"
  date_part="${stamp:0:8}"
  hour_part="${stamp:9:4}"
  product="$(grep -E "^h60_${date_part}_${hour_part}_fdk\.nc\.gz$" "$LISTING" | LC_ALL=C sort | head -n 1 || true)"
  if [[ -z "$product" ]]; then
    missing=$((missing + 1))
    echo "H60B exact frame unavailable: $stamp (no matching native product)."
    continue
  fi
  product="${product##*/}"
  matched=$((matched + 1))
  archive="$OUT/$stamp.h60b.gz"
  if [[ -s "$archive" ]] && "$PHP_BIN" "$VALIDATOR" "$archive" "$product" >/dev/null 2>&1; then
    published=$((published + 1))
    echo "H60B exact frame already verified: $stamp"
    continue
  fi

  download="$WORK/$product"
  DOWNLOAD_ERROR="$WORK/ftp-download-error.log"
  DOWNLOAD_URL="$SOURCE_BASE/$product"
  if ! curl --silent --show-error --fail --location --connect-timeout 15 --max-time 180 --retry 2 --retry-delay 5 "$DOWNLOAD_URL" -o "$download"; then
    echo "H60B HTTPS source download failed: $product; continuing with the remaining scheduled frames." >&2
    failed=$((failed + 1))
    continue
  fi
  if [[ ! -s "$download" ]]; then
    failed=$((failed + 1))
    echo "H60B exact frame download was empty: $stamp; continuing with the remaining scheduled frames." >&2
    continue
  fi
  if ! "$DECODER" "$download" "$OUT" 0.2; then
    failed=$((failed + 1))
    echo "H60B exact frame decode failed: $stamp; continuing with the remaining scheduled frames." >&2
    continue
  fi
  if ! "$PHP_BIN" "$VALIDATOR" "$archive" "$product"; then
    failed=$((failed + 1))
    echo "H60B exact frame validation failed: $stamp; continuing with the remaining scheduled frames." >&2
    continue
  fi
  published=$((published + 1))
done

# Missing products are normal optional-feed gaps. A failed transfer/decode is
# reported only after all other exact scheduled frames have been attempted.
echo "H60B quarter-hour candidate refresh complete: $published published/verified, $missing missing, $failed failed, ${#FRAME_TIMES[@]} candidate frames."
if [[ "$failed" -gt 0 ]]; then
  exit 1
fi
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +33 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done
