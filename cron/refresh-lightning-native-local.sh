#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/lightning-refresh.lock"
NATIVE="$ROOT/tools/mtg-lightning/native/linux-x86_64"
DECODER="$NATIVE/bin/decode_lightning"
EUMDAC_ROOT="$NATIVE/eumdac"
COLLECTION="EO:EUM:DAT:0691"

fail() { echo "MTG-LI native refresh failed: $*" >&2; exit 1; }
[[ -r "$ENV_FILE" ]] || fail "private config/observed-feeds.env is missing or unreadable."
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
: "${EUMDAC_USER:?EUMDAC_USER is missing from the private observed-feed environment}"
: "${EUMDAC_PW:?EUMDAC_PW is missing from the private observed-feed environment}"
[[ -x "$DECODER" ]] || fail "packaged native MTG-LI decoder is missing or not executable."
EUMDAC_BIN="$(find "$EUMDAC_ROOT" -type f -name eumdac -perm /111 -print -quit 2>/dev/null || true)"
[[ -n "$EUMDAC_BIN" && -x "$EUMDAC_BIN" ]] || fail "official EUMDAC 4 standalone Linux client is missing."
command -v flock >/dev/null 2>&1 || fail "flock is required for crash-safe worker locking."
PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || fail "PHP CLI is unavailable."
"$PHP_BIN" -r 'exit(class_exists("ZipArchive") ? 0 : 1);' || fail "PHP ZipArchive extension is required for safe product extraction."

CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
[[ "$CACHE_ROOT" = /* ]] || fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path."
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-staging}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/lightning" ;;
  live) OUT="$CACHE_ROOT/lightning" ;;
  *) fail "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." ;;
esac

mkdir -p "$ROOT/storage/locks" "$ROOT/storage/observed-feed-state/eumdac" "$OUT"
chmod 700 "$ROOT/storage/observed-feed-state" "$ROOT/storage/observed-feed-state/eumdac"
exec 9>"$LOCK_FILE"
if flock -n -E 200 9; then
  :
else
  status=$?
  [[ "$status" -eq 200 ]] && { echo "MTG-LI refresh skipped: another local refresh is already running."; exit 0; }
  exit "$status"
fi

WORK="$(mktemp -d "$ROOT/storage/.lightning-refresh.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
export EUMDAC_HOME="$ROOT/storage/observed-feed-state/eumdac"
export LD_LIBRARY_PATH="$(dirname "$EUMDAC_BIN"):$NATIVE/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

NOW="$(date -u '+%Y-%m-%dT%H:%M:%S')"
START="$(date -u -d '40 minutes ago' '+%Y-%m-%dT%H:%M:%S')"
PRODUCT_LIST="$WORK/products.txt"
"$EUMDAC_BIN" auth
"$EUMDAC_BIN" search -c "$COLLECTION" --start "$START" --end "$NOW" \
  --sort sensing --desc --limit 6 > "$PRODUCT_LIST"
mapfile -t PRODUCT_IDS < <(grep -E '^[[:alnum:]][[:alnum:]_.+-]*$' "$PRODUCT_LIST" | awk '!seen[$0]++')
[[ "${#PRODUCT_IDS[@]}" -gt 0 ]] || fail "EUMETSAT returned no recent MTG-LI products."

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
"$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
  -p "${PRODUCT_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir

"$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
BODY_COUNT="$(find "$NETCDF_DIR" -type f \( -iname '*BODY*.nc' -o -iname '*BODY*.nc4' \) | wc -l | tr -d ' ')"
[[ "$BODY_COUNT" -gt 0 ]] || fail "Downloaded products contain no MTG-LI BODY NetCDF chunks."

STAGED_JSON="$WORK/latest.json"
"$DECODER" --input-dir "$NETCDF_DIR" --output "$STAGED_JSON"
"$PHP_BIN" "$ROOT/tools/mtg-lightning/publish_local.php" "$STAGED_JSON" "$OUT"

echo "MTG-LI native refresh complete: ${#PRODUCT_IDS[@]} product(s), $BODY_COUNT BODY NetCDF chunk(s), target=$TARGET."
