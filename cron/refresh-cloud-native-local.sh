#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOG_DIR="$ROOT/storage/logs"
LOG_FILE="$LOG_DIR/mtg-fci-cloud.log"
mkdir -p "$LOG_DIR"
exec > >(tee -a "$LOG_FILE") 2>&1
printf "\n[%s] MTG-FCI CLM native refresh started.\n" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"

ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/cloud-refresh.lock"
STATUS_FILE="$ROOT/storage/observed-feed-state/cloud-refresh.json"
NATIVE="$ROOT/tools/mtg-cloud/native/linux-x86_64"
DECODER="$NATIVE/bin/decode_fci_cloud"
EUMDAC_ROOT="$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac"
COLLECTION="EO:EUM:DAT:0678"
PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
STEP="initialising"
LAST_ERROR=""
PUBLISHED=0
NEW_PRODUCT_PATHS=()

write_status() {
  [[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || return 0
  mkdir -p "$(dirname "$STATUS_FILE")" || return 0
  GAUGEIQ_STATUS_PATH="$STATUS_FILE" GAUGEIQ_STATUS="$1" GAUGEIQ_STAGE="$STEP" GAUGEIQ_MESSAGE="$2" \
    "$PHP_BIN" -r '
      $path = getenv("GAUGEIQ_STATUS_PATH");
      $existing = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
      $data = is_array($existing) ? $existing : [];
      $status = getenv("GAUGEIQ_STATUS");
      $data["status"] = $status;
      $data["stage"] = getenv("GAUGEIQ_STAGE");
      $data["updated_at"] = gmdate("c");
      $data["message"] = getenv("GAUGEIQ_MESSAGE");
      if ($status === "online") $data["last_success_at"] = $data["updated_at"];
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
    write_status "skipped" "Another local MTG-FCI cloud refresh is already running."
  elif [[ "$exit_code" -eq 0 && "$STEP" == "published" ]]; then
    write_status "online" "$LAST_ERROR"
  else
    [[ -n "$LAST_ERROR" ]] || LAST_ERROR="Worker exited with code $exit_code."
    write_status "failed" "$LAST_ERROR"
    if [[ "$PUBLISHED" -eq 0 ]]; then
      for path in "${NEW_PRODUCT_PATHS[@]}"; do [[ -z "$path" ]] || rm -f "$path"; done
    fi
  fi
  [[ -z "${WORK:-}" ]] || rm -rf "$WORK"
  exit "$exit_code"
}
trap finish EXIT

handle_worker_error() {
  local status="$1" line="$2"
  LAST_ERROR="MTG-FCI CLM stage $STEP failed at worker line $line (exit code $status). See GaugeIQ System logs: mtg-fci-cloud.log."
  echo "$LAST_ERROR" >&2
  exit "$status"
}
trap 'handle_worker_error "$?" "$LINENO"' ERR

fail() {
  LAST_ERROR="$*"
  echo "MTG-FCI CLM native refresh failed: $LAST_ERROR" >&2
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
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || fail "PHP CLI is unavailable."
[[ -f "$DECODER" ]] || fail "packaged native MTG-FCI cloud decoder is missing."
if [[ ! -x "$DECODER" ]]; then chmod 0755 "$DECODER" 2>/dev/null || fail "native MTG-FCI cloud decoder execute permission could not be restored."; fi
[[ -s "$NATIVE/proj-data/proj.db" ]] || fail "packaged PROJ database is missing from the native cloud runtime."
EUMDAC_BIN="$EUMDAC_ROOT/eumdac"
[[ -f "$EUMDAC_BIN" ]] || fail "official EUMDAC 4 standalone Linux client is missing at $EUMDAC_BIN"
if [[ ! -x "$EUMDAC_BIN" ]]; then chmod 0755 "$EUMDAC_BIN" 2>/dev/null || fail "EUMDAC client execute permission could not be restored."; fi
command -v flock >/dev/null 2>&1 || fail "flock is required for cloud worker locking."
"$PHP_BIN" -r 'exit(class_exists("ZipArchive") ? 0 : 1);' || fail "PHP ZipArchive extension is required for safe product extraction."
"$PHP_BIN" -r 'exit(extension_loaded("gd") ? 0 : 1);' || fail "PHP GD extension is required for cloud mask PNG conversion."

CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
[[ "$CACHE_ROOT" = /* ]] || fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path."
CLOUD_ROOT="$CACHE_ROOT/eumetsat/cloud"
PRODUCTS_ROOT="$CLOUD_ROOT/products"
mkdir -p "$ROOT/storage/locks" "$ROOT/storage/observed-feed-state/eumdac-cloud" "$PRODUCTS_ROOT"
chmod 700 "$ROOT/storage/observed-feed-state" "$ROOT/storage/observed-feed-state/eumdac-cloud"
exec 9>"$LOCK_FILE"
STEP="locking"
if flock -n -E 200 9; then
  :
else
  status=$?
  if [[ "$status" -eq 200 ]]; then
    STEP="lock_busy"
    echo "MTG-FCI CLM refresh skipped: another local refresh is already running."
    exit 0
  fi
  exit "$status"
fi

write_status "running" "Acquiring and validating MTG-FCI CLM NetCDF products."

WORK="$(mktemp -d "$ROOT/storage/.cloud-refresh.XXXXXX")"
TILE_LIST="$WORK/validate-tile-list.txt"
printf '2 2 2\n' > "$TILE_LIST"
PYINSTALLER_TMP="$WORK/pyinstaller-tmp"
mkdir -m 700 "$PYINSTALLER_TMP"
export TMPDIR="$PYINSTALLER_TMP" TEMP="$PYINSTALLER_TMP" TMP="$PYINSTALLER_TMP"
export EUMDAC_HOME="$ROOT/storage/observed-feed-state/eumdac-cloud"
export LD_LIBRARY_PATH="$(dirname "$EUMDAC_BIN"):$ROOT/tools/mtg-lightning/native/linux-x86_64/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
export PROJ_LIB="$NATIVE/proj-data"
export PROJ_DATA="$NATIVE/proj-data"

NOW="$(date -u '+%Y-%m-%dT%H:%M:%S')"
START="$(date -u -d '6 hours ago' '+%Y-%m-%dT%H:%M:%S')"
PRODUCT_LIST="$WORK/products.txt"
STEP="authentication"
"$EUMDAC_BIN" auth
STEP="product_search"
"$EUMDAC_BIN" search -c "$COLLECTION" --start "$START" --end "$NOW" \
  --sort sensing --desc --limit 100 > "$PRODUCT_LIST"

declare -A PRODUCT_BY_EPOCH=()
declare -A START_BY_EPOCH=()
declare -A END_BY_EPOCH=()
latest_epoch=0
while IFS= read -r product_id; do
  [[ "$product_id" =~ L2PF_OPE_([0-9]{14})_([0-9]{14}) ]] || continue
  product_start="${BASH_REMATCH[1]}"
  product_end="${BASH_REMATCH[2]}"
  end_date="${product_end:0:4}-${product_end:4:2}-${product_end:6:2} ${product_end:8:2}:${product_end:10:2}:${product_end:12:2}"
  start_date="${product_start:0:4}-${product_start:4:2}-${product_start:6:2} ${product_start:8:2}:${product_start:10:2}:${product_start:12:2}"
  epoch="$(date -u -d "$end_date" +%s)"
  [[ "$epoch" -gt 0 ]] || continue
  if [[ -z "${PRODUCT_BY_EPOCH[$epoch]:-}" ]]; then
    PRODUCT_BY_EPOCH[$epoch]="$product_id"
    START_BY_EPOCH[$epoch]="$product_start"
    END_BY_EPOCH[$epoch]="$product_end"
  fi
  (( epoch > latest_epoch )) && latest_epoch="$epoch"
done < <(sed '/^[[:space:]]*$/d' "$PRODUCT_LIST")

[[ "$latest_epoch" -gt 0 ]] || fail "EUMETSAT returned no parseable MTG-FCI CLM product identifiers."
age_seconds=$(( $(date -u +%s) - latest_epoch ))
(( age_seconds <= 1800 )) || fail "Latest MTG-FCI CLM product is delayed by ${age_seconds}s; retaining the last published cloud catalogue."

SEQUENCE_INPUT="$WORK/cloud-sequence-products.tsv"
SEQUENCE_OUTPUT="$WORK/cloud-sequence-selection.tsv"
: > "$SEQUENCE_INPUT"
for epoch in "${!PRODUCT_BY_EPOCH[@]}"; do
  printf '%s\t%s\n' "$epoch" "${PRODUCT_BY_EPOCH[$epoch]}" >> "$SEQUENCE_INPUT"
done
STEP="sequence_selection"
if ! bash "$ROOT/tools/mtg-cloud/select_cloud_sequence.sh" "$SEQUENCE_INPUT" > "$SEQUENCE_OUTPUT"; then
  fail "Four complete MTG-FCI cloud products are not available at hourly or 30-minute cadence."
fi
SELECTED_CADENCE="$(sed -n '1p' "$SEQUENCE_OUTPUT")"
SELECTED_EPOCHS=()
SELECTED_IDS=()
while read -r epoch product_id; do
  [[ "$epoch" =~ ^[0-9]+$ && -n "$product_id" ]] || continue
  SELECTED_EPOCHS+=("$epoch")
  SELECTED_IDS+=("$product_id")
done < <(tail -n +2 "$SEQUENCE_OUTPUT")
[[ "${#SELECTED_IDS[@]}" -eq 4 ]] || fail "Cloud sequence selector returned an incomplete frame set."

NEED_DOWNLOAD_IDS=()
declare -A CACHED_VALID_BY_EPOCH=()
for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  hash="$(printf '%s' "$product_id" | sha256sum | cut -c1-12)"
  final_path="$PRODUCTS_ROOT/${product_end}_${hash}.nc"
  SELECTED_FINAL_PATHS+=("$final_path")
  if [[ -s "$final_path" ]]; then
    validation_dir="$WORK/cache-validation-$product_end"
    if "$DECODER" "$final_path" "$TILE_LIST" "$validation_dir" >/dev/null 2>&1; then
      CACHED_VALID_BY_EPOCH[$epoch]=1
    else
      NEED_DOWNLOAD_IDS+=("$product_id")
    fi
  else
    NEED_DOWNLOAD_IDS+=("$product_id")
  fi
done

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
if [[ "${#NEED_DOWNLOAD_IDS[@]}" -gt 0 ]]; then
  STEP="product_download"
  "$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
    -p "${NEED_DOWNLOAD_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir
  STEP="archive_extraction"
  "$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
fi

MANIFEST_INPUT="$WORK/final-products.tsv"
: > "$MANIFEST_INPUT"
READY_DIR="$WORK/ready"
mkdir -p "$READY_DIR"
READY_FINAL_PATHS=()
READY_STAGED_PATHS=()

for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_start="${START_BY_EPOCH[$epoch]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  final_path="${SELECTED_FINAL_PATHS[$index]}"
  start_iso="${product_start:0:4}-${product_start:4:2}-${product_start:6:2}T${product_start:8:2}:${product_start:10:2}:${product_start:12:2}Z"
  end_iso="${product_end:0:4}-${product_end:4:2}-${product_end:6:2}T${product_end:8:2}:${product_end:10:2}:${product_end:12:2}Z"
  frame_iso="$(date -u -d "@$epoch" '+%Y-%m-%dT%H:%M:%SZ')"
  if [[ "${CACHED_VALID_BY_EPOCH[$epoch]:-0}" != "1" ]]; then
    nc_path="$(find "$NETCDF_DIR" -type f \( -iname '*.nc' -o -iname '*.nc4' \) | grep -F "_${product_start}_${product_end}_" | head -n 1 || true)"
    [[ -n "$nc_path" && -s "$nc_path" ]] || fail "No NetCDF file was extracted for product $product_id."
    validation_dir="$WORK/validation-$product_end"
    STEP="native_validation"
    "$DECODER" "$nc_path" "$TILE_LIST" "$validation_dir"
    test -s "$validation_dir/2/2/2.bin"
    staged_path="$READY_DIR/$(basename "$final_path")"
    cp "$nc_path" "$staged_path"
    test -s "$staged_path"
    READY_FINAL_PATHS+=("$final_path")
    READY_STAGED_PATHS+=("$staged_path")
  fi
  printf '%s\t%s\t%s\t%s\t%s\n' "$frame_iso" "$product_id" "$final_path" "$start_iso" "$end_iso" >> "$MANIFEST_INPUT"
done

STEP="staged_product_publication"
for index in "${!READY_FINAL_PATHS[@]}"; do
  mv "${READY_STAGED_PATHS[$index]}" "${READY_FINAL_PATHS[$index]}"
  NEW_PRODUCT_PATHS+=("${READY_FINAL_PATHS[$index]}")
done

STEP="catalogue_publication"
"$PHP_BIN" "$ROOT/tools/mtg-cloud/publish_cloud_catalogue.php" "$WORK/final-products.tsv" "$SELECTED_CADENCE"
PUBLISHED=1
STEP="published"
LAST_ERROR="Published four MTG-FCI CLM NetCDF products at $SELECTED_CADENCE-second cadence."
echo "MTG-FCI CLM native refresh complete: four product(s), cadence=$SELECTED_CADENCE seconds."
\t' read -r epoch product_id; do
  [[ "$epoch" =~ ^[0-9]+$ && -n "$product_id" ]] || continue
  SELECTED_EPOCHS+=("$epoch")
  SELECTED_IDS+=("$product_id")
done < <(tail -n +2 "$SEQUENCE_OUTPUT")
[[ "${#SELECTED_IDS[@]}" -eq 4 ]] || fail "Cloud sequence selector returned an incomplete frame set."

SELECTED_FINAL_PATHS=()
NEED_DOWNLOAD_IDS=()
declare -A CACHED_VALID_BY_EPOCH=()
for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  hash="$(printf '%s' "$product_id" | sha256sum | cut -c1-12)"
  final_path="$PRODUCTS_ROOT/${product_end}_${hash}.nc"
  SELECTED_FINAL_PATHS+=("$final_path")
  if [[ -s "$final_path" ]]; then
    validation_dir="$WORK/cache-validation-$product_end"
    if "$DECODER" "$final_path" "$TILE_LIST" "$validation_dir" >/dev/null 2>&1; then
      CACHED_VALID_BY_EPOCH[$epoch]=1
    else
      NEED_DOWNLOAD_IDS+=("$product_id")
    fi
  else
    NEED_DOWNLOAD_IDS+=("$product_id")
  fi
done

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
if [[ "${#NEED_DOWNLOAD_IDS[@]}" -gt 0 ]]; then
  STEP="product_download"
  "$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
    -p "${NEED_DOWNLOAD_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir
  STEP="archive_extraction"
  "$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
fi

MANIFEST_INPUT="$WORK/final-products.tsv"
: > "$MANIFEST_INPUT"
READY_DIR="$WORK/ready"
mkdir -p "$READY_DIR"
READY_FINAL_PATHS=()
READY_STAGED_PATHS=()

for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_start="${START_BY_EPOCH[$epoch]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  final_path="${SELECTED_FINAL_PATHS[$index]}"
  start_iso="${product_start:0:4}-${product_start:4:2}-${product_start:6:2}T${product_start:8:2}:${product_start:10:2}:${product_start:12:2}Z"
  end_iso="${product_end:0:4}-${product_end:4:2}-${product_end:6:2}T${product_end:8:2}:${product_end:10:2}:${product_end:12:2}Z"
  frame_iso="$(date -u -d "@$epoch" '+%Y-%m-%dT%H:%M:%SZ')"
  if [[ "${CACHED_VALID_BY_EPOCH[$epoch]:-0}" != "1" ]]; then
    nc_path="$(find "$NETCDF_DIR" -type f \( -iname '*.nc' -o -iname '*.nc4' \) | grep -F "_${product_start}_${product_end}_" | head -n 1 || true)"
    [[ -n "$nc_path" && -s "$nc_path" ]] || fail "No NetCDF file was extracted for product $product_id."
    validation_dir="$WORK/validation-$product_end"
    STEP="native_validation"
    "$DECODER" "$nc_path" "$TILE_LIST" "$validation_dir"
    test -s "$validation_dir/2/2/2.bin"
    staged_path="$READY_DIR/$(basename "$final_path")"
    cp "$nc_path" "$staged_path"
    test -s "$staged_path"
    READY_FINAL_PATHS+=("$final_path")
    READY_STAGED_PATHS+=("$staged_path")
  fi
  printf '%s\t%s\t%s\t%s\t%s\n' "$frame_iso" "$product_id" "$final_path" "$start_iso" "$end_iso" >> "$MANIFEST_INPUT"
done

STEP="staged_product_publication"
for index in "${!READY_FINAL_PATHS[@]}"; do
  mv "${READY_STAGED_PATHS[$index]}" "${READY_FINAL_PATHS[$index]}"
  NEW_PRODUCT_PATHS+=("${READY_FINAL_PATHS[$index]}")
done

STEP="catalogue_publication"
"$PHP_BIN" "$ROOT/tools/mtg-cloud/publish_cloud_catalogue.php" "$WORK/final-products.tsv" "$SELECTED_CADENCE"
PUBLISHED=1
STEP="published"
LAST_ERROR="Published four MTG-FCI CLM NetCDF products at $SELECTED_CADENCE-second cadence."
echo "MTG-FCI CLM native refresh complete: four product(s), cadence=$SELECTED_CADENCE seconds."

SELECTED_FINAL_PATHS=()
NEED_DOWNLOAD_IDS=()
declare -A CACHED_VALID_BY_EPOCH=()
for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  hash="$(printf '%s' "$product_id" | sha256sum | cut -c1-12)"
  final_path="$PRODUCTS_ROOT/${product_end}_${hash}.nc"
  SELECTED_FINAL_PATHS+=("$final_path")
  if [[ -s "$final_path" ]]; then
    validation_dir="$WORK/cache-validation-$product_end"
    if "$DECODER" "$final_path" "$TILE_LIST" "$validation_dir" >/dev/null 2>&1; then
      CACHED_VALID_BY_EPOCH[$epoch]=1
    else
      NEED_DOWNLOAD_IDS+=("$product_id")
    fi
  else
    NEED_DOWNLOAD_IDS+=("$product_id")
  fi
done

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
if [[ "${#NEED_DOWNLOAD_IDS[@]}" -gt 0 ]]; then
  STEP="product_download"
  "$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
    -p "${NEED_DOWNLOAD_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir
  STEP="archive_extraction"
  "$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
fi

MANIFEST_INPUT="$WORK/final-products.tsv"
: > "$MANIFEST_INPUT"
READY_DIR="$WORK/ready"
mkdir -p "$READY_DIR"
READY_FINAL_PATHS=()
READY_STAGED_PATHS=()

for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_start="${START_BY_EPOCH[$epoch]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  final_path="${SELECTED_FINAL_PATHS[$index]}"
  start_iso="${product_start:0:4}-${product_start:4:2}-${product_start:6:2}T${product_start:8:2}:${product_start:10:2}:${product_start:12:2}Z"
  end_iso="${product_end:0:4}-${product_end:4:2}-${product_end:6:2}T${product_end:8:2}:${product_end:10:2}:${product_end:12:2}Z"
  frame_iso="$(date -u -d "@$epoch" '+%Y-%m-%dT%H:%M:%SZ')"
  if [[ "${CACHED_VALID_BY_EPOCH[$epoch]:-0}" != "1" ]]; then
    nc_path="$(find "$NETCDF_DIR" -type f \( -iname '*.nc' -o -iname '*.nc4' \) | grep -F "_${product_start}_${product_end}_" | head -n 1 || true)"
    [[ -n "$nc_path" && -s "$nc_path" ]] || fail "No NetCDF file was extracted for product $product_id."
    validation_dir="$WORK/validation-$product_end"
    STEP="native_validation"
    "$DECODER" "$nc_path" "$TILE_LIST" "$validation_dir"
    test -s "$validation_dir/2/2/2.bin"
    staged_path="$READY_DIR/$(basename "$final_path")"
    cp "$nc_path" "$staged_path"
    test -s "$staged_path"
    READY_FINAL_PATHS+=("$final_path")
    READY_STAGED_PATHS+=("$staged_path")
  fi
  printf '%s\t%s\t%s\t%s\t%s\n' "$frame_iso" "$product_id" "$final_path" "$start_iso" "$end_iso" >> "$MANIFEST_INPUT"
done

STEP="staged_product_publication"
for index in "${!READY_FINAL_PATHS[@]}"; do
  mv "${READY_STAGED_PATHS[$index]}" "${READY_FINAL_PATHS[$index]}"
  NEW_PRODUCT_PATHS+=("${READY_FINAL_PATHS[$index]}")
done

STEP="catalogue_publication"
"$PHP_BIN" "$ROOT/tools/mtg-cloud/publish_cloud_catalogue.php" "$WORK/final-products.tsv" "$SELECTED_CADENCE"
PUBLISHED=1
STEP="published"
LAST_ERROR="Published four MTG-FCI CLM NetCDF products at $SELECTED_CADENCE-second cadence."
echo "MTG-FCI CLM native refresh complete: four product(s), cadence=$SELECTED_CADENCE seconds."
\t' read -r epoch product_id; do
  [[ "$epoch" =~ ^[0-9]+$ && -n "$product_id" ]] || continue
  SELECTED_EPOCHS+=("$epoch")
  SELECTED_IDS+=("$product_id")
done < <(tail -n +2 "$SEQUENCE_OUTPUT")
[[ "${#SELECTED_IDS[@]}" -eq 4 ]] || fail "Cloud sequence selector returned an incomplete frame set."

SELECTED_FINAL_PATHS=()
NEED_DOWNLOAD_IDS=()
declare -A CACHED_VALID_BY_EPOCH=()
for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  hash="$(printf '%s' "$product_id" | sha256sum | cut -c1-12)"
  final_path="$PRODUCTS_ROOT/${product_end}_${hash}.nc"
  SELECTED_FINAL_PATHS+=("$final_path")
  if [[ -s "$final_path" ]]; then
    validation_dir="$WORK/cache-validation-$product_end"
    if "$DECODER" "$final_path" "$TILE_LIST" "$validation_dir" >/dev/null 2>&1; then
      CACHED_VALID_BY_EPOCH[$epoch]=1
    else
      NEED_DOWNLOAD_IDS+=("$product_id")
    fi
  else
    NEED_DOWNLOAD_IDS+=("$product_id")
  fi
done

DOWNLOAD_DIR="$WORK/download"
NETCDF_DIR="$WORK/netcdf"
mkdir -p "$DOWNLOAD_DIR" "$NETCDF_DIR"
if [[ "${#NEED_DOWNLOAD_IDS[@]}" -gt 0 ]]; then
  STEP="product_download"
  "$EUMDAC_BIN" download -y --no-progress-bars -c "$COLLECTION" \
    -p "${NEED_DOWNLOAD_IDS[@]}" -o "$DOWNLOAD_DIR" --onedir
  STEP="archive_extraction"
  "$PHP_BIN" "$ROOT/tools/mtg-lightning/extract_product_archives.php" "$DOWNLOAD_DIR" "$NETCDF_DIR"
fi

MANIFEST_INPUT="$WORK/final-products.tsv"
: > "$MANIFEST_INPUT"
READY_DIR="$WORK/ready"
mkdir -p "$READY_DIR"
READY_FINAL_PATHS=()
READY_STAGED_PATHS=()

for index in "${!SELECTED_IDS[@]}"; do
  epoch="${SELECTED_EPOCHS[$index]}"
  product_id="${SELECTED_IDS[$index]}"
  product_start="${START_BY_EPOCH[$epoch]}"
  product_end="${END_BY_EPOCH[$epoch]}"
  final_path="${SELECTED_FINAL_PATHS[$index]}"
  start_iso="${product_start:0:4}-${product_start:4:2}-${product_start:6:2}T${product_start:8:2}:${product_start:10:2}:${product_start:12:2}Z"
  end_iso="${product_end:0:4}-${product_end:4:2}-${product_end:6:2}T${product_end:8:2}:${product_end:10:2}:${product_end:12:2}Z"
  frame_iso="$(date -u -d "@$epoch" '+%Y-%m-%dT%H:%M:%SZ')"
  if [[ "${CACHED_VALID_BY_EPOCH[$epoch]:-0}" != "1" ]]; then
    nc_path="$(find "$NETCDF_DIR" -type f \( -iname '*.nc' -o -iname '*.nc4' \) | grep -F "_${product_start}_${product_end}_" | head -n 1 || true)"
    [[ -n "$nc_path" && -s "$nc_path" ]] || fail "No NetCDF file was extracted for product $product_id."
    validation_dir="$WORK/validation-$product_end"
    STEP="native_validation"
    "$DECODER" "$nc_path" "$TILE_LIST" "$validation_dir"
    test -s "$validation_dir/2/2/2.bin"
    staged_path="$READY_DIR/$(basename "$final_path")"
    cp "$nc_path" "$staged_path"
    test -s "$staged_path"
    READY_FINAL_PATHS+=("$final_path")
    READY_STAGED_PATHS+=("$staged_path")
  fi
  printf '%s\t%s\t%s\t%s\t%s\n' "$frame_iso" "$product_id" "$final_path" "$start_iso" "$end_iso" >> "$MANIFEST_INPUT"
done

STEP="staged_product_publication"
for index in "${!READY_FINAL_PATHS[@]}"; do
  mv "${READY_STAGED_PATHS[$index]}" "${READY_FINAL_PATHS[$index]}"
  NEW_PRODUCT_PATHS+=("${READY_FINAL_PATHS[$index]}")
done

STEP="catalogue_publication"
"$PHP_BIN" "$ROOT/tools/mtg-cloud/publish_cloud_catalogue.php" "$WORK/final-products.tsv" "$SELECTED_CADENCE"
PUBLISHED=1
STEP="published"
LAST_ERROR="Published four MTG-FCI CLM NetCDF products at $SELECTED_CADENCE-second cadence."
echo "MTG-FCI CLM native refresh complete: four product(s), cadence=$SELECTED_CADENCE seconds."
