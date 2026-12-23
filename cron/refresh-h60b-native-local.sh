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
HOST="ftphsaf.meteoam.it"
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
: "${HSAF_FTP_USER:?HSAF_FTP_USER is missing from the private observed-feed environment}"
: "${HSAF_FTP_PASSWORD:?HSAF_FTP_PASSWORD is missing from the private observed-feed environment}"
[[ -f "$DECODER" ]] || fail "packaged native H60B decoder is absent: $DECODER. Install a GaugeIQ release that includes the native H60B runtime."
# cPanel Git checkouts and some archive extraction paths can lose executable
# mode bits. Restore the mode for the packaged binary when it is present.
if [[ ! -x "$DECODER" ]]; then
  chmod 0755 "$DECODER" 2>/dev/null || fail "packaged native H60B decoder is present but not executable, and its execute permission could not be restored: $DECODER"
fi
[[ -x "$DECODER" ]] || fail "packaged native H60B decoder is still not executable: $DECODER"
[[ -s "$PROJ_LIB/proj.db" ]] || fail "bundled PROJ datum database is missing."
command -v curl >/dev/null 2>&1 || fail "curl is required for authenticated H-SAF FTP acquisition."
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
NETRC="$WORK/netrc"
trap 'rm -rf "$WORK"' EXIT
if [[ "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *chmod 600 "$NETRC"

list_remote_dir() {
  local directory="$1" destination="$2" error_file="$WORK/ftp-list-error.log" status
  if curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 3 \
      --list-only --netrc-file "$NETRC" "ftp://$HOST${directory%/}/" -o "$destination" 2>"$error_file"; then
    return 0
  else
    status=$?
  fi
  if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$error_file"; then
    fail "H-SAF FTP rejected account access (530). Verify the registered H-SAF username/password and product entitlement; changing the remote directory cannot resolve an authentication denial."
  fi
  cat "$error_file" >&2
  return "$status"
}
has_h60b_products() { grep -E '\.nc\.gz$' "$1" >/dev/null 2>&1; }

REMOTE_DIR="${HSAF_FTP_REMOTE_DIR:-}"
if [[ -n "$REMOTE_DIR" ]]; then
  CANDIDATES=("$REMOTE_DIR")
else
  CANDIDATES=(
    "/products/h60B/h60_cur_mon_data"
    "/products/h60B/h60B_cur_mon_data"
    "/products/h60/h60_cur_mon_data"
    "/h60B/h60_cur_mon_data"
    "/h60B/h60B_cur_mon_data"
    "/h60/h60_cur_mon_data"
  )
fi

LISTING="$WORK/listing.txt"
FOUND=""
for directory in "${CANDIDATES[@]}"; do
  if list_remote_dir "$directory" "$LISTING" && has_h60b_products "$LISTING"; then
    FOUND="$directory"
    break
  fi
done

if [[ -z "$FOUND" && -z "$REMOTE_DIR" ]]; then
  ROOT_LIST="$WORK/root-list.txt"
  if list_remote_dir "/" "$ROOT_LIST"; then
    PARENTS=("/")
    while IFS= read -r entry; do
      name="${entry%/}"; name="${name##*/}"
      case "${name,,}" in products|h60|h60b) PARENTS+=("/$name") ;; esac
    done < "$ROOT_LIST"
    for parent in "${PARENTS[@]}"; do
      PARENT_LIST="$WORK/parent-list.txt"
      list_remote_dir "$parent" "$PARENT_LIST" || continue
      while IFS= read -r entry; do
        child_name="${entry%/}"; child_name="${child_name##*/}"
        case "${child_name,,}" in
          h60|h60b)
            if [[ "$parent" = "/" ]]; then child="/$child_name"; else child="${parent%/}/$child_name"; fi
            CHILD_LIST="$WORK/child-list.txt"
            list_remote_dir "$child" "$CHILD_LIST" || continue
            while IFS= read -r subentry; do
              subname="${subentry%/}"; subname="${subname##*/}"
              case "${subname,,}" in
                h60_cur_mon_data|h60b_cur_mon_data)
                  candidate="${child%/}/$subname"
                  if list_remote_dir "$candidate" "$LISTING" && has_h60b_products "$LISTING"; then
                    FOUND="$candidate"; break 3
                  fi
                  ;;
              esac
            done < "$CHILD_LIST"
            ;;
        esac
      done < "$PARENT_LIST"
    done
  fi
fi
[[ -n "$FOUND" ]] || fail "could not discover an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

# The shared scheduler supplies four exact UTC timestamps. Decode only the
# matching native NetCDF files; never select the newest file as a substitute.
IFS=',' read -r -a FRAME_TIMES <<< "${GAUGEIQ_OBSERVATION_FRAME_TIMES:-}"
[[ "${#FRAME_TIMES[@]}" -eq 4 ]] || fail "four exact GAUGEIQ_OBSERVATION_FRAME_TIMES are required."
declare -A TARGET_STAMPS=()
for frame_time in "${FRAME_TIMES[@]}"; do
  [[ "$frame_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z$ ]] || fail "invalid observation timestamp (expected UTC minute boundary): $frame_time"
  TARGET_STAMPS["${frame_time:0:4}${frame_time:5:2}${frame_time:8:2}T${frame_time:11:2}${frame_time:14:2}Z"]=1
done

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
  product="$(grep -E "_${date_part}_${hour_part}_" "$LISTING" | LC_ALL=C sort | head -n 1 || true)"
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
  if ! curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
      --netrc-file "$NETRC" "ftp://$HOST$FOUND/$product" -o "$download" 2>"$DOWNLOAD_ERROR"; then
    if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$DOWNLOAD_ERROR"; then
      fail "H-SAF FTP rejected account access (530) while downloading a product. Verify the registered H-SAF username/password and product entitlement."
    fi
    cat "$DOWNLOAD_ERROR" >&2
    failed=$((failed + 1))
    echo "H60B exact frame download failed: $stamp; continuing with the remaining scheduled frames." >&2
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
echo "H60B exact-frame refresh complete: $published published/verified, $missing missing, $failed failed, four scheduled frames."
if [[ "$failed" -gt 0 ]]; then
  exit 1
fi
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done
\n'* || "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *chmod 600 "$NETRC"

list_remote_dir() {
  local directory="$1" destination="$2" error_file="$WORK/ftp-list-error.log" status
  if curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 3 \
      --list-only --netrc-file "$NETRC" "ftp://$HOST${directory%/}/" -o "$destination" 2>"$error_file"; then
    return 0
  else
    status=$?
  fi
  if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$error_file"; then
    fail "H-SAF FTP rejected account access (530). Verify the registered H-SAF username/password and product entitlement; changing the remote directory cannot resolve an authentication denial."
  fi
  cat "$error_file" >&2
  return "$status"
}
has_h60b_products() { grep -E '\.nc\.gz$' "$1" >/dev/null 2>&1; }

REMOTE_DIR="${HSAF_FTP_REMOTE_DIR:-}"
if [[ -n "$REMOTE_DIR" ]]; then
  CANDIDATES=("$REMOTE_DIR")
else
  CANDIDATES=(
    "/products/h60B/h60_cur_mon_data"
    "/products/h60B/h60B_cur_mon_data"
    "/products/h60/h60_cur_mon_data"
    "/h60B/h60_cur_mon_data"
    "/h60B/h60B_cur_mon_data"
    "/h60/h60_cur_mon_data"
  )
fi

LISTING="$WORK/listing.txt"
FOUND=""
for directory in "${CANDIDATES[@]}"; do
  if list_remote_dir "$directory" "$LISTING" && has_h60b_products "$LISTING"; then
    FOUND="$directory"
    break
  fi
done

if [[ -z "$FOUND" && -z "$REMOTE_DIR" ]]; then
  ROOT_LIST="$WORK/root-list.txt"
  if list_remote_dir "/" "$ROOT_LIST"; then
    PARENTS=("/")
    while IFS= read -r entry; do
      name="${entry%/}"; name="${name##*/}"
      case "${name,,}" in products|h60|h60b) PARENTS+=("/$name") ;; esac
    done < "$ROOT_LIST"
    for parent in "${PARENTS[@]}"; do
      PARENT_LIST="$WORK/parent-list.txt"
      list_remote_dir "$parent" "$PARENT_LIST" || continue
      while IFS= read -r entry; do
        child_name="${entry%/}"; child_name="${child_name##*/}"
        case "${child_name,,}" in
          h60|h60b)
            if [[ "$parent" = "/" ]]; then child="/$child_name"; else child="${parent%/}/$child_name"; fi
            CHILD_LIST="$WORK/child-list.txt"
            list_remote_dir "$child" "$CHILD_LIST" || continue
            while IFS= read -r subentry; do
              subname="${subentry%/}"; subname="${subname##*/}"
              case "${subname,,}" in
                h60_cur_mon_data|h60b_cur_mon_data)
                  candidate="${child%/}/$subname"
                  if list_remote_dir "$candidate" "$LISTING" && has_h60b_products "$LISTING"; then
                    FOUND="$candidate"; break 3
                  fi
                  ;;
              esac
            done < "$CHILD_LIST"
            ;;
        esac
      done < "$PARENT_LIST"
    done
  fi
fi
[[ -n "$FOUND" ]] || fail "could not discover an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

# The shared scheduler supplies four exact UTC timestamps. Decode only the
# matching native NetCDF files; never select the newest file as a substitute.
IFS=',' read -r -a FRAME_TIMES <<< "${GAUGEIQ_OBSERVATION_FRAME_TIMES:-}"
[[ "${#FRAME_TIMES[@]}" -eq 4 ]] || fail "four exact GAUGEIQ_OBSERVATION_FRAME_TIMES are required."
declare -A TARGET_STAMPS=()
for frame_time in "${FRAME_TIMES[@]}"; do
  [[ "$frame_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z$ ]] || fail "invalid observation timestamp (expected UTC minute boundary): $frame_time"
  TARGET_STAMPS["${frame_time:0:4}${frame_time:5:2}${frame_time:8:2}T${frame_time:11:2}${frame_time:14:2}Z"]=1
done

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
  product="$(grep -E "_${date_part}_${hour_part}_" "$LISTING" | LC_ALL=C sort | head -n 1 || true)"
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
  if ! curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
      --netrc-file "$NETRC" "ftp://$HOST$FOUND/$product" -o "$download" 2>"$DOWNLOAD_ERROR"; then
    if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$DOWNLOAD_ERROR"; then
      fail "H-SAF FTP rejected account access (530) while downloading a product. Verify the registered H-SAF username/password and product entitlement."
    fi
    cat "$DOWNLOAD_ERROR" >&2
    failed=$((failed + 1))
    echo "H60B exact frame download failed: $stamp; continuing with the remaining scheduled frames." >&2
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
echo "H60B exact-frame refresh complete: $published published/verified, $missing missing, $failed failed, four scheduled frames."
if [[ "$failed" -gt 0 ]]; then
  exit 1
fi
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done
\r'* ]]; then
  fail "H-SAF credentials must not contain newline characters."
fi

# curl only added quoted .netrc credentials in 7.84.0. Always quoting even
# ordinary credentials sends literal quote characters on older cPanel builds,
# which produces an FTP 530 despite correct account details.
CURL_VERSION="$(curl --version | sed -n '1s/^curl \([0-9][0-9.]*\).*/\1/p')"
[[ -n "$CURL_VERSION" ]] || fail "Could not determine the installed curl version."
IFS=. read -r CURL_MAJOR CURL_MINOR _ <<< "$CURL_VERSION"
NETRC_QUOTED_SUPPORTED=0
if (( CURL_MAJOR > 7 || (CURL_MAJOR == 7 && CURL_MINOR >= 84) )); then
  NETRC_QUOTED_SUPPORTED=1
fi
netrc_value() {
  local value="$1"
  if [[ "$value" != *[[:space:]]* && "$value" != *'"'* ]]; then
    printf '%s' "$value"
    return
  fi
  (( NETRC_QUOTED_SUPPORTED == 1 )) || fail "This cPanel curl version cannot safely encode whitespace or quotes in H-SAF credentials; upgrade curl to 7.84.0 or later."
  [[ "$value" != *'\'* ]] || fail "A backslash in H-SAF credentials cannot be represented safely by this curl .netrc format."
  [[ "$value" != *$'\t'* ]] || fail "A tab in H-SAF credentials cannot be represented safely by this curl .netrc format."
  value="\${value//\"/\\\"}"
  printf '"%s"' "$value"
}
printf 'machine %s login %s password %s\n' "$HOST" "$(netrc_value "$HSAF_FTP_USER")" "$(netrc_value "$HSAF_FTP_PASSWORD")" > "$NETRC"
chmod 600 "$NETRC"

list_remote_dir() {
  local directory="$1" destination="$2" error_file="$WORK/ftp-list-error.log" status
  if curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 3 \
      --list-only --netrc-file "$NETRC" "ftp://$HOST${directory%/}/" -o "$destination" 2>"$error_file"; then
    return 0
  else
    status=$?
  fi
  if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$error_file"; then
    fail "H-SAF FTP rejected account access (530). Verify the registered H-SAF username/password and product entitlement; changing the remote directory cannot resolve an authentication denial."
  fi
  cat "$error_file" >&2
  return "$status"
}
has_h60b_products() { grep -E '\.nc\.gz$' "$1" >/dev/null 2>&1; }

REMOTE_DIR="${HSAF_FTP_REMOTE_DIR:-}"
if [[ -n "$REMOTE_DIR" ]]; then
  CANDIDATES=("$REMOTE_DIR")
else
  CANDIDATES=(
    "/products/h60B/h60_cur_mon_data"
    "/products/h60B/h60B_cur_mon_data"
    "/products/h60/h60_cur_mon_data"
    "/h60B/h60_cur_mon_data"
    "/h60B/h60B_cur_mon_data"
    "/h60/h60_cur_mon_data"
  )
fi

LISTING="$WORK/listing.txt"
FOUND=""
for directory in "${CANDIDATES[@]}"; do
  if list_remote_dir "$directory" "$LISTING" && has_h60b_products "$LISTING"; then
    FOUND="$directory"
    break
  fi
done

if [[ -z "$FOUND" && -z "$REMOTE_DIR" ]]; then
  ROOT_LIST="$WORK/root-list.txt"
  if list_remote_dir "/" "$ROOT_LIST"; then
    PARENTS=("/")
    while IFS= read -r entry; do
      name="${entry%/}"; name="${name##*/}"
      case "${name,,}" in products|h60|h60b) PARENTS+=("/$name") ;; esac
    done < "$ROOT_LIST"
    for parent in "${PARENTS[@]}"; do
      PARENT_LIST="$WORK/parent-list.txt"
      list_remote_dir "$parent" "$PARENT_LIST" || continue
      while IFS= read -r entry; do
        child_name="${entry%/}"; child_name="${child_name##*/}"
        case "${child_name,,}" in
          h60|h60b)
            if [[ "$parent" = "/" ]]; then child="/$child_name"; else child="${parent%/}/$child_name"; fi
            CHILD_LIST="$WORK/child-list.txt"
            list_remote_dir "$child" "$CHILD_LIST" || continue
            while IFS= read -r subentry; do
              subname="${subentry%/}"; subname="${subname##*/}"
              case "${subname,,}" in
                h60_cur_mon_data|h60b_cur_mon_data)
                  candidate="${child%/}/$subname"
                  if list_remote_dir "$candidate" "$LISTING" && has_h60b_products "$LISTING"; then
                    FOUND="$candidate"; break 3
                  fi
                  ;;
              esac
            done < "$CHILD_LIST"
            ;;
        esac
      done < "$PARENT_LIST"
    done
  fi
fi
[[ -n "$FOUND" ]] || fail "could not discover an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

# The shared scheduler supplies four exact UTC timestamps. Decode only the
# matching native NetCDF files; never select the newest file as a substitute.
IFS=',' read -r -a FRAME_TIMES <<< "${GAUGEIQ_OBSERVATION_FRAME_TIMES:-}"
[[ "${#FRAME_TIMES[@]}" -eq 4 ]] || fail "four exact GAUGEIQ_OBSERVATION_FRAME_TIMES are required."
declare -A TARGET_STAMPS=()
for frame_time in "${FRAME_TIMES[@]}"; do
  [[ "$frame_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z$ ]] || fail "invalid observation timestamp (expected UTC minute boundary): $frame_time"
  TARGET_STAMPS["${frame_time:0:4}${frame_time:5:2}${frame_time:8:2}T${frame_time:11:2}${frame_time:14:2}Z"]=1
done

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
  product="$(grep -E "_${date_part}_${hour_part}_" "$LISTING" | LC_ALL=C sort | head -n 1 || true)"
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
  if ! curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
      --netrc-file "$NETRC" "ftp://$HOST$FOUND/$product" -o "$download" 2>"$DOWNLOAD_ERROR"; then
    if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$DOWNLOAD_ERROR"; then
      fail "H-SAF FTP rejected account access (530) while downloading a product. Verify the registered H-SAF username/password and product entitlement."
    fi
    cat "$DOWNLOAD_ERROR" >&2
    failed=$((failed + 1))
    echo "H60B exact frame download failed: $stamp; continuing with the remaining scheduled frames." >&2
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
echo "H60B exact-frame refresh complete: $published published/verified, $missing missing, $failed failed, four scheduled frames."
if [[ "$failed" -gt 0 ]]; then
  exit 1
fi
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done
\t'/\\t}"
  printf '"%s"' "$value"
}
printf 'machine %s login %s password %s\n' "$HOST" "$(netrc_value "$HSAF_FTP_USER")" "$(netrc_value "$HSAF_FTP_PASSWORD")" > "$NETRC"
chmod 600 "$NETRC"

list_remote_dir() {
  local directory="$1" destination="$2" error_file="$WORK/ftp-list-error.log" status
  if curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 3 \
      --list-only --netrc-file "$NETRC" "ftp://$HOST${directory%/}/" -o "$destination" 2>"$error_file"; then
    return 0
  else
    status=$?
  fi
  if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$error_file"; then
    fail "H-SAF FTP rejected account access (530). Verify the registered H-SAF username/password and product entitlement; changing the remote directory cannot resolve an authentication denial."
  fi
  cat "$error_file" >&2
  return "$status"
}
has_h60b_products() { grep -E '\.nc\.gz$' "$1" >/dev/null 2>&1; }

REMOTE_DIR="${HSAF_FTP_REMOTE_DIR:-}"
if [[ -n "$REMOTE_DIR" ]]; then
  CANDIDATES=("$REMOTE_DIR")
else
  CANDIDATES=(
    "/products/h60B/h60_cur_mon_data"
    "/products/h60B/h60B_cur_mon_data"
    "/products/h60/h60_cur_mon_data"
    "/h60B/h60_cur_mon_data"
    "/h60B/h60B_cur_mon_data"
    "/h60/h60_cur_mon_data"
  )
fi

LISTING="$WORK/listing.txt"
FOUND=""
for directory in "${CANDIDATES[@]}"; do
  if list_remote_dir "$directory" "$LISTING" && has_h60b_products "$LISTING"; then
    FOUND="$directory"
    break
  fi
done

if [[ -z "$FOUND" && -z "$REMOTE_DIR" ]]; then
  ROOT_LIST="$WORK/root-list.txt"
  if list_remote_dir "/" "$ROOT_LIST"; then
    PARENTS=("/")
    while IFS= read -r entry; do
      name="${entry%/}"; name="${name##*/}"
      case "${name,,}" in products|h60|h60b) PARENTS+=("/$name") ;; esac
    done < "$ROOT_LIST"
    for parent in "${PARENTS[@]}"; do
      PARENT_LIST="$WORK/parent-list.txt"
      list_remote_dir "$parent" "$PARENT_LIST" || continue
      while IFS= read -r entry; do
        child_name="${entry%/}"; child_name="${child_name##*/}"
        case "${child_name,,}" in
          h60|h60b)
            if [[ "$parent" = "/" ]]; then child="/$child_name"; else child="${parent%/}/$child_name"; fi
            CHILD_LIST="$WORK/child-list.txt"
            list_remote_dir "$child" "$CHILD_LIST" || continue
            while IFS= read -r subentry; do
              subname="${subentry%/}"; subname="${subname##*/}"
              case "${subname,,}" in
                h60_cur_mon_data|h60b_cur_mon_data)
                  candidate="${child%/}/$subname"
                  if list_remote_dir "$candidate" "$LISTING" && has_h60b_products "$LISTING"; then
                    FOUND="$candidate"; break 3
                  fi
                  ;;
              esac
            done < "$CHILD_LIST"
            ;;
        esac
      done < "$PARENT_LIST"
    done
  fi
fi
[[ -n "$FOUND" ]] || fail "could not discover an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

# The shared scheduler supplies four exact UTC timestamps. Decode only the
# matching native NetCDF files; never select the newest file as a substitute.
IFS=',' read -r -a FRAME_TIMES <<< "${GAUGEIQ_OBSERVATION_FRAME_TIMES:-}"
[[ "${#FRAME_TIMES[@]}" -eq 4 ]] || fail "four exact GAUGEIQ_OBSERVATION_FRAME_TIMES are required."
declare -A TARGET_STAMPS=()
for frame_time in "${FRAME_TIMES[@]}"; do
  [[ "$frame_time" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z$ ]] || fail "invalid observation timestamp (expected UTC minute boundary): $frame_time"
  TARGET_STAMPS["${frame_time:0:4}${frame_time:5:2}${frame_time:8:2}T${frame_time:11:2}${frame_time:14:2}Z"]=1
done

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
  product="$(grep -E "_${date_part}_${hour_part}_" "$LISTING" | LC_ALL=C sort | head -n 1 || true)"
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
  if ! curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
      --netrc-file "$NETRC" "ftp://$HOST$FOUND/$product" -o "$download" 2>"$DOWNLOAD_ERROR"; then
    if grep -Eqi '(^|[^0-9])530([^0-9]|$)|access denied|login denied|authentication failed' "$DOWNLOAD_ERROR"; then
      fail "H-SAF FTP rejected account access (530) while downloading a product. Verify the registered H-SAF username/password and product entitlement."
    fi
    cat "$DOWNLOAD_ERROR" >&2
    failed=$((failed + 1))
    echo "H60B exact frame download failed: $stamp; continuing with the remaining scheduled frames." >&2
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
echo "H60B exact-frame refresh complete: $published published/verified, $missing missing, $failed failed, four scheduled frames."
if [[ "$failed" -gt 0 ]]; then
  exit 1
fi
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done
