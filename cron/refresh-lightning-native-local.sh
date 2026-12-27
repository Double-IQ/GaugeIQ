#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOG_DIR="$ROOT/storage/logs"
LOG_FILE="$LOG_DIR/eumetsat-prefetch.log"
mkdir -p "$LOG_DIR"
LOG_CAPTURE="$(mktemp "$LOG_DIR/.mtg-li-lightning.XXXXXX")"
exec >/dev/null 2>"$LOG_CAPTURE"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/lightning-refresh.lock"
STATUS_FILE="$ROOT/storage/observed-feed-state/lightning-refresh.json"
NATIVE="$ROOT/tools/mtg-lightning/native/linux-x86_64"
DECODER="$NATIVE/bin/decode_lightning"
EUMDAC_ROOT="$NATIVE/eumdac"
COLLECTION="EO:EUM:DAT:0691"
PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
STEP="initialising"
LAST_ERROR=""

log_stage_complete() {
  printf '[%s] [LIGHTNING] [OK] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" >> "$LOG_FILE"
}
log_stage_start() {
  printf '[%s] [LIGHTNING] [RUNNING] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" >> "$LOG_FILE"
}
log_section() {
  printf '\n========== LIGHTNING | %s | %s ==========\n' "$1" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
}

write_status() {
  [[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || return 0
  mkdir -p "$(dirname "$STATUS_FILE")" || return 0
  GAUGEIQ_STATUS_PATH="$STATUS_FILE" GAUGEIQ_STATUS="$1" GAUGEIQ_STAGE="$STEP" GAUGEIQ_MESSAGE="$2" GAUGEIQ_STATUS_PAYLOAD="${STAGED_JSON:-}" \
    "$PHP_BIN" -r '
      $path = getenv("GAUGEIQ_STATUS_PATH");
      $existing = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
      $data = is_array($existing) ? $existing : [];
      $status = getenv("GAUGEIQ_STATUS");
      $data["status"] = $status;
      $data["stage"] = getenv("GAUGEIQ_STAGE");
      $data["updated_at"] = gmdate("c");
      $data["message"] = getenv("GAUGEIQ_MESSAGE");
      if ($status === "online") {
        $data["last_success_at"] = $data["updated_at"];
        $payloadPath = getenv("GAUGEIQ_STATUS_PAYLOAD");
        $payload = $payloadPath !== "" && is_file($payloadPath)
          ? json_decode((string)@file_get_contents($payloadPath), true)
          : null;
        if (is_array($payload)) {
          $data["source_coverage_end"] = (string)($payload["source_coverage_end"] ?? "");
          $data["generated_at"] = (string)($payload["generated_at"] ?? "");
          $data["detection_count"] = (int)($payload["count"] ?? 0);
        }
      }
      $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $tmp = $path . ".tmp." . getmypid();
      if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $path)) {
        @unlink($tmp);
        exit(1);
      }
    ' || true
}

finish() {
  local exit_code=$?
  trap - EXIT
  if [[ "$STEP" == "lock_busy" && "$exit_code" -eq 0 ]]; then
    write_status "skipped" "Another local lightning refresh is already running."
  elif [[ "$exit_code" -eq 0 && "$STEP" == "published" ]]; then
    write_status "online" "$LAST_ERROR"
  else
    [[ -n "$LAST_ERROR" ]] || LAST_ERROR="Worker exited with code $exit_code."
    write_status "failed" "$LAST_ERROR"
  fi
  if [[ "$STEP" == "lock_busy" && "$exit_code" -eq 0 ]]; then
    printf '\n========== LIGHTNING | SKIPPED | %s =========\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
    printf '[%s] [LIGHTNING] [SKIPPED] another refresh is already running.\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
  elif [[ "$exit_code" -eq 0 && "$STEP" == "published" ]]; then
    printf '\n========== LIGHTNING | RUN COMPLETED | %s =========\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
    printf '[%s] [LIGHTNING] [OK] process completed successfully.\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
  else
    {
      printf '\n========== LIGHTNING | RUN FAILED | %s =========\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
      printf '[%s] [LIGHTNING] [ERROR] failed at stage %s (exit code %s).\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$STEP" "$exit_code"
      cat "$LOG_CAPTURE"
    } >> "$LOG_FILE"
  fi
  rm -f "$LOG_CAPTURE"
  [[ -z "${WORK:-}" ]] || rm -rf "$WORK"
  exit "$exit_code"
}
trap finish EXIT

handle_worker_error() {
  local status="$1" line="$2"
  LAST_ERROR="MTG-LI stage $STEP failed at worker line $line (exit code $status). See GaugeIQ System logs: eumetsat-prefetch.log."
  echo "$LAST_ERROR" >&2
  exit "$status"
}
trap 'handle_worker_error "$?" "$LINENO"' ERR

fail() {
  LAST_ERROR="$*"
  echo "MTG-LI native refresh failed: $LAST_ERROR" >&2
  exit 1
}

[[ -r "$ENV_FILE" ]] || fail "private config/observed-feeds.env is missing or unreadable."
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
: "${EUMDAC_USER:?EUMDAC_USER is missing from the private observed-feed environment}"
: "${EUMDAC_PW:?EUMDAC_PW is missing from the private observed-feed environment}"
[[ -x "$DECODER" ]] || fail "packaged native MTG-LI decoder is missing or not executable."
EUMDAC_BIN="$EUMDAC_ROOT/eumdac"
[[ -f "$EUMDAC_BIN" ]] || fail "official EUMDAC 4 standalone Linux client is not installed at the expected path: $EUMDAC_BIN"
# Some cPanel File Manager/archive extraction paths discard executable bits.
# Restore the known packaged client's execute permission instead of treating
# an otherwise-present 17 MB runtime as missing.
if [[ ! -x "$EUMDAC_BIN" ]]; then
  chmod 0755 "$EUMDAC_BIN" 2>/dev/null || fail "official EUMDAC client is present but not executable, and its execute permission could not be restored: $EUMDAC_BIN"
fi
[[ -x "$EUMDAC_BIN" ]] || fail "official EUMDAC client is present but still not executable: $EUMDAC_BIN"
command -v flock >/dev/null 2>&1 || fail "flock is required for crash-safe worker locking."
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || fail "PHP CLI is unavailable."
"$PHP_BIN" -r 'exit(class_exists("ZipArchive") ? 0 : 1);' || fail "PHP ZipArchive extension is required for safe product extraction."

CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
[[ "$CACHE_ROOT" = /* ]] || fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path."
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-live}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/lightning" ;;
  live) OUT="$CACHE_ROOT/lightning" ;;
  *) fail "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." ;;
esac

mkdir -p "$ROOT/storage/locks" "$ROOT/storage/observed-feed-state/eumdac-lightning" "$OUT"
chmod 700 "$ROOT/storage/observed-feed-state" "$ROOT/storage/observed-feed-state/eumdac-lightning"
exec 9>"$LOCK_FILE"
STEP="locking"
if flock -n -E 200 9; then
  :
else
  status=$?
  if [[ "$status" -eq 200 ]]; then
    STEP="lock_busy"
    echo "MTG-LI refresh skipped: another local refresh is already running."
    exit 0
  fi
  exit "$status"
fi

write_status "running" "Acquiring and validating MTG-LI lightning products."

WORK="$(mktemp -d "$ROOT/storage/.lightning-refresh.XXXXXX")"
# PyInstaller's one-file EUMDAC client extracts libpython into a temporary
# directory. Shared /tmp may be mounted noexec on cPanel, preventing the
# dynamic loader from mapping that library. Keep extraction private and on
# GaugeIQ's application filesystem instead.
PYINSTALLER_TMP="$WORK/pyinstaller-tmp"
mkdir -m 700 "$PYINSTALLER_TMP"
export TMPDIR="$PYINSTALLER_TMP" TEMP="$PYINSTALLER_TMP" TMP="$PYINSTALLER_TMP"
# The EXIT handler below records the result and removes this private work directory.
export EUMDAC_HOME="$ROOT/storage/observed-feed-state/eumdac-lightning"
export LD_LIBRARY_PATH="$(dirname "$EUMDAC_BIN"):$NATIVE/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

NOW="$(date -u '+%Y-%m-%dT%H:%M:%S')"
# Search a bounded 90-minute acquisition window to tolerate delayed catalogue
# delivery. Publication still rejects source coverage older than 45 minutes.
START="$(date -u -d '90 minutes ago' '+%Y-%m-%dT%H:%M:%S')"
PRODUCT_LIST="$WORK/products.txt"
printf '\n========== LIGHTNING | RUN STARTED | %s =========\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$LOG_FILE"
STEP="authentication"
"$EUMDAC_BIN" auth
log_stage_complete "authentication"
STEP="product_search"
"$EUMDAC_BIN" search -c "$COLLECTION" --start "$START" --end "$NOW" \
  --sort sensing --desc --limit 12 > "$PRODUCT_LIST"
log_stage_complete "product search"
mapfile -t PRODUCT_IDS < <(sed '/^[[:space:]]*$/d' "$PRODUCT_LIST" | awk '!seen[$0]++')
[[ "${#PRODUCT_IDS[@]}" -gt 0 ]] || fail "EUMETSAT returned no MTG-LI products in the 90-minute search window."

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
STEP="product_download"
"$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
  -p "${PRODUCT_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir
log_stage_complete "product download"

STEP="archive_extraction"
"$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
log_stage_complete "archive extraction"
log_section "POST-DOWNLOAD PROCESSING"
log_stage_start "checking extracted MTG-LI BODY NetCDF chunks"
BODY_COUNT="$(find "$NETCDF_DIR" -type f \( -iname '*BODY*.nc' -o -iname '*BODY*.nc4' \) | wc -l | tr -d ' ')"
[[ "$BODY_COUNT" -gt 0 ]] || fail "Downloaded products contain no MTG-LI BODY NetCDF chunks."
log_stage_complete "found $BODY_COUNT MTG-LI BODY NetCDF chunk(s); extracted_bytes=$(du -sb "$NETCDF_DIR" | awk '{print $1}')"

STAGED_JSON="$WORK/latest.json"
STEP="native_decode"
log_stage_start "decoding products=${#PRODUCT_IDS[@]} BODY_chunks=$BODY_COUNT input_bytes=$(du -sb "$NETCDF_DIR" | awk '{print $1}') into flash detections"
"$DECODER" --input-dir "$NETCDF_DIR" --output "$STAGED_JSON"
[[ -s "$STAGED_JSON" ]] || fail "Native lightning decoder produced no output JSON."
log_stage_complete "native NetCDF decode output_bytes=$(stat -c '%s' "$STAGED_JSON")"

STEP="publication"
log_stage_start "validating and publishing lightning detections target=$TARGET"
"$PHP_BIN" "$ROOT/tools/mtg-lightning/publish_local.php" "$STAGED_JSON" "$OUT"
log_stage_complete "validated lightning publication target=$TARGET published_json_bytes=$(stat -c '%s' "$STAGED_JSON")"

STEP="published"
LAST_ERROR="Published ${#PRODUCT_IDS[@]} product(s), $BODY_COUNT BODY NetCDF chunk(s); target=$TARGET."
echo "MTG-LI native refresh complete: ${#PRODUCT_IDS[@]} product(s), $BODY_COUNT BODY NetCDF chunk(s), target=$TARGET."
