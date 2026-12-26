#!/usr/bin/env bash
set -euo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${GAUGEIQ_RAIN_SERVER_ENV:-$ROOT/tools/h60b-home-server/.env}"
[[ -r "$ENV_FILE" ]] || { echo "Missing private config: $ENV_FILE" >&2; exit 1; }
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a

: "${HSAF_FTP_USER:?HSAF_FTP_USER is required}"
: "${HSAF_FTP_PASSWORD:?HSAF_FTP_PASSWORD is required}"
: "${GAUGEIQ_CLOUD_CATALOGUE_URL:?GAUGEIQ_CLOUD_CATALOGUE_URL is required}"
: "${GAUGEIQ_RAIN_INGEST_URL:?GAUGEIQ_RAIN_INGEST_URL is required}"
: "${GAUGEIQ_RAIN_TIMELINE_URL:?GAUGEIQ_RAIN_TIMELINE_URL is required}"
: "${GAUGEIQ_RAIN_STATUS_URL:?GAUGEIQ_RAIN_STATUS_URL is required}"
: "${GAUGEIQ_RAIN_SERVER_TOKEN:?GAUGEIQ_RAIN_SERVER_TOKEN is required}"

HSAF_FTP_HOST="${HSAF_FTP_HOST:-ftphsaf.meteoam.it}"
HSAF_FTP_REMOTE_DIR="${HSAF_FTP_REMOTE_DIR:-/h60/h60_cur_mon_data}"
DATA_ROOT="${GAUGEIQ_RAIN_DATA_DIR:-$ROOT/storage/h60b-home-server}"
DOWNLOAD_DIR="$DATA_ROOT/downloads"
NATIVE_DIR="$DATA_ROOT/native"
STATE_DIR="$DATA_ROOT/state"
DECODER="${GAUGEIQ_H60B_DECODER:-$ROOT/tools/h60b-home-server/bin/decode_h60b}"
SYNC_PHASE="initializing"
SYNC_LAST_ERROR="Home rain-server sync exited before publication completed."
WORK=""

report_sync_exit() {
  local result=$?
  trap - EXIT
  if (( result != 0 )) && command -v jq >/dev/null 2>&1 && command -v curl >/dev/null 2>&1; then
    local report
    report="$(jq -cn --arg phase "$SYNC_PHASE" --arg message "$SYNC_LAST_ERROR" --argjson exitCode "$result" \
      '{status:"failed",phase:$phase,message:$message,exitCode:$exitCode}' 2>/dev/null || true)"
    if [[ -n "$report" ]]; then
      curl --silent --show-error --fail --location --connect-timeout 10 --max-time 20 \
        -H "X-GaugeIQ-Rain-Token: $GAUGEIQ_RAIN_SERVER_TOKEN" \
        -H 'Content-Type: application/json' --data-binary "$report" \
        "$GAUGEIQ_RAIN_STATUS_URL" -o /dev/null 2>/dev/null || true
    fi
  fi
  if [[ -n "$WORK" ]]; then rm -rf -- "$WORK"; fi
  exit "$result"
}
trap report_sync_exit EXIT

mkdir -p "$DOWNLOAD_DIR" "$NATIVE_DIR" "$STATE_DIR"

for command_name in curl jq date gzip flock head wc od tr; do
  command -v "$command_name" >/dev/null 2>&1 || {
    SYNC_LAST_ERROR="Required command missing: $command_name"
    echo "$SYNC_LAST_ERROR" >&2
    exit 1
  }
done
[[ -x "$DECODER" ]] || {
  SYNC_LAST_ERROR="Native H60B decoder is missing or not executable: $DECODER"
  echo "$SYNC_LAST_ERROR" >&2
  echo "Build it with: bash tools/h60b-home-server/build-native-decoder.sh" >&2
  exit 1
}

LOCK_FILE="$STATE_DIR/sync.lock"
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
  echo "Rain sync skipped: another run is active."
  exit 0
fi

WORK="$(mktemp -d "$STATE_DIR/.sync.XXXXXX")"
NETRC="$WORK/hsaf.netrc"
netrc_user="${HSAF_FTP_USER//\\\\/\\\\\\\\}"
netrc_user="${netrc_user//\"/\\\"}"
netrc_password="${HSAF_FTP_PASSWORD//\\\\/\\\\\\\\}"
netrc_password="${netrc_password//\"/\\\"}"
printf 'machine %s login "%s" password "%s"\n' "$HSAF_FTP_HOST" "$netrc_user" "$netrc_password" > "$NETRC"
chmod 0600 "$NETRC"

valid_native_archive() {
  local archive_path="$1"
  local expected_time="$2"
  local header_path="$WORK/native-header.bin"
  local header_magic header_epoch header_count expected_epoch
  [[ -s "$archive_path" ]] || return 1
  gzip -t "$archive_path" >/dev/null 2>&1 || return 1
  set +o pipefail
  gzip -dc "$archive_path" 2>/dev/null | head -c 20 > "$header_path"
  local header_status=$?
  set -o pipefail
  [[ "$header_status" -eq 0 && "$(wc -c < "$header_path")" -eq 20 ]] || return 1
  header_magic="$(head -c 8 "$header_path")"
  [[ "$header_magic" == "GIQH60B1" ]] || return 1
  header_epoch="$(od -An -tu8 -j 8 -N 8 "$header_path" | tr -d '[:space:]')"
  header_count="$(od -An -tu4 -j 16 -N 4 "$header_path" | tr -d '[:space:]')"
  expected_epoch="$(date -u -d "$expected_time" +%s)"
  [[ "$header_epoch" == "$expected_epoch" && "$header_count" =~ ^[0-9]+$ ]] || return 1
  (( header_count <= 20000000 ))
}

CATALOGUE="$WORK/cloud-catalogue.json"
FTP_LIST="$WORK/h60b-listing.txt"
SYNC_PHASE="cloud-catalogue"
SYNC_LAST_ERROR="GaugeIQ cloud timestamp catalogue request failed."
echo "Fetching GaugeIQ's current cloud timestamp catalogue."
curl --silent --show-error --fail --location --connect-timeout 15 --max-time 60 \
  -H "X-GaugeIQ-Rain-Token: $GAUGEIQ_RAIN_SERVER_TOKEN" \
  "$GAUGEIQ_CLOUD_CATALOGUE_URL" -o "$CATALOGUE"
[[ "$(jq -r '.sourceMode // empty' "$CATALOGUE")" == "cloud-catalogue" ]] || {
  echo "GaugeIQ did not return a valid cloud-catalogue response." >&2
  exit 1
}
[[ "$(jq -r '.intervalTargetSeconds // 0' "$CATALOGUE")" == "3600" &&
   "$(jq -r '.frameLimit // 0' "$CATALOGUE")" == "4" ]] || {
  echo "GaugeIQ cloud catalogue does not advertise the expected hourly four-frame timeline contract." >&2
  exit 1
}
jq -e '(.regions | type == "array") and (.regions | length > 0) and all(.regions[]; (.bounds | type == "array" and length == 4 and all(.[]; type == "number")))' "$CATALOGUE" >/dev/null || {
  echo "GaugeIQ did not return valid configured map-region bounds for rain clipping." >&2
  exit 1
}
REGION_MIN_LON="$(jq -r '[.regions[].bounds[0]] | min' "$CATALOGUE")"
REGION_MIN_LAT="$(jq -r '[.regions[].bounds[1]] | min' "$CATALOGUE")"
REGION_MAX_LON="$(jq -r '[.regions[].bounds[2]] | max' "$CATALOGUE")"
REGION_MAX_LAT="$(jq -r '[.regions[].bounds[3]] | max' "$CATALOGUE")"
REGION_BOUNDS_JSON="$(jq -cn --argjson west "$REGION_MIN_LON" --argjson south "$REGION_MIN_LAT" --argjson east "$REGION_MAX_LON" --argjson north "$REGION_MAX_LAT" '[$west,$south,$east,$north]')"
BOUNDS_STATE="$STATE_DIR/region-bounds.json"
BOUNDS_CHANGED=true
if [[ -s "$BOUNDS_STATE" ]] && jq -e --argjson current "$REGION_BOUNDS_JSON" '. == $current' "$BOUNDS_STATE" >/dev/null; then
  BOUNDS_CHANGED=false
fi
mapfile -t CLOUD_TIMES < <(jq -r '.cloudTimes[]?' "$CATALOGUE")
(("${#CLOUD_TIMES[@]}" > 0)) || {
  SYNC_PHASE="cloud-catalogue"
  SYNC_LAST_ERROR="No eligible cloud observations were returned; the last published timeline was retained."
  echo "$SYNC_LAST_ERROR" >&2
  exit 1
}

SYNC_PHASE="hsaf-listing"
SYNC_LAST_ERROR="H-SAF H60B FTP catalogue listing failed."
echo "Listing H-SAF H60B filenames before downloading any data."
FTP_BASE="ftp://$HSAF_FTP_HOST$HSAF_FTP_REMOTE_DIR/"
curl --silent --show-error --fail --ftp-pasv --netrc-file "$NETRC" \
  --connect-timeout 20 --max-time 120 --list-only "$FTP_BASE" -o "$FTP_LIST"

declare -A CLOUD_BY_EPOCH=()
declare -A RAIN_FILE_BY_EPOCH=()
declare -A LOCAL_SOURCE_BY_EPOCH=()
declare -A LOCAL_ARCHIVE_BY_EPOCH=()
for cloud_time in "${CLOUD_TIMES[@]}"; do
  [[ "$cloud_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] || continue
  epoch="$(date -u -d "$cloud_time" +%s)"
  CLOUD_BY_EPOCH["$epoch"]="$cloud_time"
done

while IFS= read -r entry; do
  filename="${entry##*/}"
  if [[ "$filename" =~ ^h60_([0-9]{8})_([0-9]{4})_fdk\.nc\.gz$ ]]; then
    ymd="${BASH_REMATCH[1]}"
    hm="${BASH_REMATCH[2]}"
    iso="${ymd:0:4}-${ymd:4:2}-${ymd:6:2}T${hm:0:2}:${hm:2:2}:00Z"
    epoch="$(date -u -d "$iso" +%s)"
    RAIN_FILE_BY_EPOCH["$epoch"]="$filename"
  fi
done < "$FTP_LIST"

# Previously selected source NetCDF files are retained locally so a new region
# clip can be rebuilt without downloading the same H60B product again.
shopt -s nullglob
for source_file in "$DOWNLOAD_DIR"/h60_*.nc.gz; do
  filename="${source_file##*/}"
  if [[ "$filename" =~ ^h60_([0-9]{8})_([0-9]{4})_fdk\.nc\.gz$ ]] && gzip -t "$source_file" >/dev/null 2>&1; then
    ymd="${BASH_REMATCH[1]}"
    hm="${BASH_REMATCH[2]}"
    iso="${ymd:0:4}-${ymd:4:2}-${ymd:6:2}T${hm:0:2}:${hm:2:2}:00Z"
    epoch="$(date -u -d "$iso" +%s)"
    LOCAL_SOURCE_BY_EPOCH["$epoch"]="$source_file"
  fi
done
if [[ "$BOUNDS_CHANGED" == false ]]; then
  for archive in "$NATIVE_DIR"/*.h60b.gz; do
    stamp="${archive##*/}"
    stamp="${stamp%.h60b.gz}"
    if [[ "$stamp" =~ ^([0-9]{8})T([0-9]{4})Z$ ]]; then
      ymd="${BASH_REMATCH[1]}"
      hm="${BASH_REMATCH[2]}"
      iso="${ymd:0:4}-${ymd:4:2}-${ymd:6:2}T${hm:0:2}:${hm:2:2}:00Z"
      epoch="$(date -u -d "$iso" +%s)"
      if valid_native_archive "$archive" "$iso"; then
        LOCAL_ARCHIVE_BY_EPOCH["$epoch"]="$archive"
      fi
    fi
  done
fi

(("${#RAIN_FILE_BY_EPOCH[@]}" > 0 || "${#LOCAL_SOURCE_BY_EPOCH[@]}" > 0 || "${#LOCAL_ARCHIVE_BY_EPOCH[@]}" > 0)) || {
  SYNC_PHASE="h60b-catalogue"
  SYNC_LAST_ERROR="The H-SAF listing contained no usable H60B products or retained exact-match frames."
  echo "The H-SAF listing contained no usable H60B products; retaining the last published timeline." >&2
  exit 1
}

# Pick the best real cloud sequence at exactly one-hour intervals. Exact
# H60B timestamp matches score first; then prefer more cloud slots; then the
# newest anchor. The anchor can move to any minute offered by both catalogues.
mapfile -t ANCHORS < <(printf '%s\n' "${!CLOUD_BY_EPOCH[@]}" | sort -nr)
best_pairs=-1
best_count=0
best_anchor=-1
best_epochs=()
for anchor in "${ANCHORS[@]}"; do
  candidate_epochs=()
  pair_count=0
  for slot in 0 1 2 3; do
    required=$((anchor - slot * 3600))
    [[ -n "${CLOUD_BY_EPOCH[$required]:-}" ]] || break
    candidate_epochs+=("$required")
    if [[ -n "${RAIN_FILE_BY_EPOCH[$required]:-}" ||
          -n "${LOCAL_SOURCE_BY_EPOCH[$required]:-}" ||
          -n "${LOCAL_ARCHIVE_BY_EPOCH[$required]:-}" ]]; then
      pair_count=$((pair_count + 1))
    fi
  done
  candidate_count="${#candidate_epochs[@]}"
  if (( pair_count > best_pairs ||
        (pair_count == best_pairs && candidate_count > best_count) ||
        (pair_count == best_pairs && candidate_count == best_count && anchor > best_anchor) )); then
    best_pairs="$pair_count"
    best_count="$candidate_count"
    best_anchor="$anchor"
    best_epochs=("${candidate_epochs[@]}")
  fi
done

(("${#best_epochs[@]}" > 0)) || {
  echo "No one-hour cloud sequence is available; retaining the last published timeline."
  exit 0
}

frames_json='[]'
keep_archives=()
keep_sources=()
acquisition_failed=false
for epoch in "${best_epochs[@]}"; do
  observation_time="${CLOUD_BY_EPOCH[$epoch]}"
  precipitation_available=false
  product="${RAIN_FILE_BY_EPOCH[$epoch]:-}"
  source_file="${LOCAL_SOURCE_BY_EPOCH[$epoch]:-}"
  stamp="$(date -u -d "@$epoch" +%Y%m%dT%H%MZ)"
  archive="$NATIVE_DIR/$stamp.h60b.gz"

  # If clipping bounds are unchanged, reuse the already validated native
  # archive and avoid re-decoding the same NetCDF on every sync.
  if [[ "$BOUNDS_CHANGED" == false && -n "${LOCAL_ARCHIVE_BY_EPOCH[$epoch]:-}" ]]; then
    archive="${LOCAL_ARCHIVE_BY_EPOCH[$epoch]}"
    keep_archives+=("$archive")
    [[ -n "$source_file" ]] && keep_sources+=("$source_file")
  else
    if [[ -n "$source_file" ]] && ! gzip -t "$source_file" >/dev/null 2>&1; then
      rm -f "$source_file"
      source_file=""
    fi
    if [[ -z "$source_file" && -n "$product" ]]; then
      source_file="$DOWNLOAD_DIR/$product"
      if [[ ! -s "$source_file" ]] || ! gzip -t "$source_file" >/dev/null 2>&1; then
        echo "Downloading exact-match H60B source: $product"
        SYNC_PHASE="h60b-download:$observation_time"
        SYNC_LAST_ERROR="H-SAF H60B download or gzip validation failed for $observation_time."
        if ! curl --silent --show-error --fail --ftp-pasv --netrc-file "$NETRC" \
            --connect-timeout 20 --max-time 240 --retry 2 --retry-delay 5 \
            "$FTP_BASE$product" -o "$source_file" || ! gzip -t "$source_file" >/dev/null 2>&1; then
          echo "H60B download failed for $observation_time; preserving the last published timeline." >&2
          acquisition_failed=true
          rm -f "$source_file"
          source_file=""
        fi
      fi
    fi

    if [[ -n "$source_file" && -s "$source_file" ]]; then
      echo "Decoding exact-match H60B source for $observation_time with current GaugeIQ region bounds."
      SYNC_PHASE="h60b-decode:$observation_time"
      SYNC_LAST_ERROR="Native H60B decode or timestamp metadata validation failed for $observation_time."
      if "$DECODER" "$source_file" "$NATIVE_DIR" 0.2 \
          "$REGION_MIN_LON" "$REGION_MIN_LAT" "$REGION_MAX_LON" "$REGION_MAX_LAT" \
          2>"$WORK/decoder-error.log" &&
          valid_native_archive "$archive" "$observation_time"; then
        keep_sources+=("$source_file")
        keep_archives+=("$archive")
      else
        decoder_error="$(tr '\r\n' ' ' < "$WORK/decoder-error.log" 2>/dev/null | head -c 500)"
        if [[ -n "$decoder_error" ]]; then
          SYNC_LAST_ERROR="Native H60B decode or timestamp metadata validation failed for $observation_time: $decoder_error"
        fi
        echo "H60B decode failed for $observation_time; preserving the last published timeline." >&2
        acquisition_failed=true
      fi
    elif [[ -n "$product" || -n "${LOCAL_SOURCE_BY_EPOCH[$epoch]:-}" ]]; then
      echo "No valid local H60B source or archive is available for $observation_time." >&2
      acquisition_failed=true
    fi
  fi

  if valid_native_archive "$archive" "$observation_time"; then
    SYNC_PHASE="h60b-upload:$observation_time"
    upload_url="${GAUGEIQ_RAIN_INGEST_URL}?time=$observation_time"
    if curl --silent --show-error --fail --location --connect-timeout 20 --max-time 180 \
        -H "X-GaugeIQ-Rain-Token: $GAUGEIQ_RAIN_SERVER_TOKEN" \
        -H 'Content-Type: application/gzip' --data-binary "@$archive" "$upload_url" \
        -o "$WORK/upload-response.json" &&
        [[ "$(jq -r '.ok // false' "$WORK/upload-response.json")" == "true" ]]; then
      precipitation_available=true
    else
      SYNC_LAST_ERROR="H60B upload failed for $observation_time."
      echo "$SYNC_LAST_ERROR Preserving the last published timeline." >&2
      acquisition_failed=true
    fi
  fi

  frames_json="$(jq -c --arg time "$observation_time" --argjson rain "$precipitation_available" \
    '. + [{time: $time, precipitationAvailable: $rain}]' <<< "$frames_json")"
done

# The decoder's latest aliases are convenience outputs, not retained animation
# frames. Remove them after every run; timestamped native archives are authoritative.
rm -f "$NATIVE_DIR/latest.h60b.gz" "$NATIVE_DIR/latest.json"

if [[ "$acquisition_failed" == true ]]; then
  SYNC_LAST_ERROR="At least one selected exact H60B match failed retrieval, decoding or upload."
  echo "$SYNC_LAST_ERROR No new timeline will be published."
  exit 1
fi

SYNC_PHASE="timeline-publish"
TIMELINE_PAYLOAD="$(jq -cn --argjson frames "$frames_json" --argjson clipBounds "$REGION_BOUNDS_JSON" \
  '{intervalSeconds: 3600, clipBounds: $clipBounds, frames: $frames}')"
echo "Publishing rolling timeline with $best_count cloud frames and $(jq '[.frames[] | select(.precipitationAvailable)] | length' <<< "$TIMELINE_PAYLOAD") exact rain matches."
curl --silent --show-error --fail --location --connect-timeout 20 --max-time 60 \
  -H "X-GaugeIQ-Rain-Token: $GAUGEIQ_RAIN_SERVER_TOKEN" \
  -H 'Content-Type: application/json' --data-binary "$TIMELINE_PAYLOAD" \
  "$GAUGEIQ_RAIN_TIMELINE_URL" -o "$WORK/timeline-response.json"
[[ "$(jq -r '.ok // false' "$WORK/timeline-response.json")" == "true" ]] || {
  SYNC_LAST_ERROR="GaugeIQ rejected the rolling timeline publication."
  echo "$SYNC_LAST_ERROR The previous published timeline remains active." >&2
  cat "$WORK/timeline-response.json" >&2
  exit 1
}

echo "Rain/cloud timeline published successfully."
jq -r '"Published frames: " + (.frameCount|tostring) + " · exact rain matches: " + (.pairedFrameCount|tostring)' "$WORK/timeline-response.json"

# Prune only after cPanel confirms publication and the new timeline has
# at least one exact rain match. A cloud-only publication must not erase the
# previous local last-good rain archive set.
paired_count="$(jq -r '.pairedFrameCount // 0' "$WORK/timeline-response.json")"
if (( paired_count > 0 )); then
  printf '%s\n' "$REGION_BOUNDS_JSON" > "$WORK/region-bounds.json"
  mv "$WORK/region-bounds.json" "$BOUNDS_STATE"
  shopt -s nullglob
  for old_archive in "$NATIVE_DIR"/*.h60b.gz; do
    keep=false
    for keep_archive in "${keep_archives[@]}"; do
      if [[ "$old_archive" == "$keep_archive" ]]; then keep=true; break; fi
    done
    [[ "$keep" == true ]] || rm -f -- "$old_archive"
  done
  for old_source in "$DOWNLOAD_DIR"/h60_*.nc.gz; do
    keep=false
    for keep_source in "${keep_sources[@]}"; do
      if [[ "$old_source" == "$keep_source" ]]; then keep=true; break; fi
    done
    [[ "$keep" == true ]] || rm -f -- "$old_source"
  done
else
  echo "No exact precipitation matches in the new timeline; retaining the previous local rain archives."
fi
