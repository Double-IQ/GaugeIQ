#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/config/observed-feeds.env"
LOCK_FILE="$ROOT/storage/locks/h60b-refresh.lock"
HOST="ftphsaf.meteoam.it"
DECODER="$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"

fail() { echo "H60B native refresh failed: $*" >&2; exit 1; }
[[ -r "$ENV_FILE" ]] || fail "private config/observed-feeds.env is missing or unreadable."
set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
: "${HSAF_FTP_USER:?HSAF_FTP_USER is missing from the private observed-feed environment}"
: "${HSAF_FTP_PASSWORD:?HSAF_FTP_PASSWORD is missing from the private observed-feed environment}"
[[ -x "$DECODER" ]] || fail "packaged native H60B decoder is missing or not executable."
command -v curl >/dev/null 2>&1 || fail "curl is required for authenticated H-SAF FTP acquisition."
command -v flock >/dev/null 2>&1 || fail "flock is required for crash-safe worker locking."

CACHE_ROOT="${GAUGEIQ_WEATHER_MAP_CACHE:-$ROOT/storage/weather-map-cache}"
[[ "$CACHE_ROOT" = /* ]] || fail "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path."
TARGET="${GAUGEIQ_OBSERVED_FEEDS_TARGET:-staging}"
case "$TARGET" in
  staging) OUT="$ROOT/storage/observed-feed-staging/h60b" ;;
  live) OUT="$CACHE_ROOT/eumetsat/native/observations" ;;
  *) fail "GAUGEIQ_OBSERVED_FEEDS_TARGET must be staging or live." ;;
esac

mkdir -p "$ROOT/storage/locks" "$OUT"
exec 9>"$LOCK_FILE"
if flock -n -E 200 9; then
  :
else
  status=$?
  [[ "$status" -eq 200 ]] && { echo "H60B refresh skipped: another local refresh is already running."; exit 0; }
  exit "$status"
fi

WORK="$(mktemp -d "$ROOT/storage/.h60b-refresh.XXXXXX")"
NETRC="$WORK/netrc"
trap 'rm -rf "$WORK"' EXIT
if [[ "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *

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
  if curl --silent --show-error --fail --ftp-pasv --list-only --netrc-file "$NETRC" \
      "ftp://$HOST$directory/" -o "$LISTING"; then
    if grep -E '\.nc\.gz$' "$LISTING" >/dev/null; then
      FOUND="$directory"
      break
    fi
  fi
done
[[ -n "$FOUND" ]] || fail "could not list an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

LATEST="$(grep -E '\.nc\.gz$' "$LISTING" | sed 's#^.*/##' | LC_ALL=C sort | tail -n 1)"
[[ -n "$LATEST" ]] || fail "H-SAF FTP directory contained no .nc.gz observations."
SOURCE_MARKER="$OUT/.latest-source"
if [[ -r "$SOURCE_MARKER" ]] && [[ "$(cat "$SOURCE_MARKER")" = "$LATEST" ]] && [[ -s "$OUT/latest.h60b.gz" ]]; then
  echo "H60B source unchanged ($LATEST); no download required."
  exit 0
fi

DOWNLOAD="$WORK/$LATEST"
curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
  --netrc-file "$NETRC" "ftp://$HOST$FOUND/$LATEST" -o "$DOWNLOAD"
[[ -s "$DOWNLOAD" ]] || fail "downloaded H60B product is empty."
"$DECODER" "$DOWNLOAD" "$OUT" 0.2
printf '%s\n' "$LATEST" > "$WORK/latest-source"
mv -f "$WORK/latest-source" "$SOURCE_MARKER"

# Keep the newest 20 timestamped archives plus the latest alias and metadata.
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done

echo "H60B native refresh complete: $LATEST -> $OUT"
\n'* || "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *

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
  if curl --silent --show-error --fail --ftp-pasv --list-only --netrc-file "$NETRC" \
      "ftp://$HOST$directory/" -o "$LISTING"; then
    if grep -E '\.nc\.gz$' "$LISTING" >/dev/null; then
      FOUND="$directory"
      break
    fi
  fi
done
[[ -n "$FOUND" ]] || fail "could not list an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

LATEST="$(grep -E '\.nc\.gz$' "$LISTING" | sed 's#^.*/##' | LC_ALL=C sort | tail -n 1)"
[[ -n "$LATEST" ]] || fail "H-SAF FTP directory contained no .nc.gz observations."
SOURCE_MARKER="$OUT/.latest-source"
if [[ -r "$SOURCE_MARKER" ]] && [[ "$(cat "$SOURCE_MARKER")" = "$LATEST" ]] && [[ -s "$OUT/latest.h60b.gz" ]]; then
  echo "H60B source unchanged ($LATEST); no download required."
  exit 0
fi

DOWNLOAD="$WORK/$LATEST"
curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
  --netrc-file "$NETRC" "ftp://$HOST$FOUND/$LATEST" -o "$DOWNLOAD"
[[ -s "$DOWNLOAD" ]] || fail "downloaded H60B product is empty."
"$DECODER" "$DOWNLOAD" "$OUT" 0.2
printf '%s\n' "$LATEST" > "$WORK/latest-source"
mv -f "$WORK/latest-source" "$SOURCE_MARKER"

# Keep the newest 20 timestamped archives plus the latest alias and metadata.
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done

echo "H60B native refresh complete: $LATEST -> $OUT"
\r'* ]]; then
  fail "H-SAF credentials must not contain newline characters."
fi
netrc_quote() {
  local value="$1"
  value="${value//\\/\\\\}"
  value="${value//\"/\\\"}"
  printf '"%s"' "$value"
}
printf 'machine %s login %s password %s\n' "$HOST" "$(netrc_quote "$HSAF_FTP_USER")" "$(netrc_quote "$HSAF_FTP_PASSWORD")" > "$NETRC"
chmod 600 "$NETRC"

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
  if curl --silent --show-error --fail --ftp-pasv --list-only --netrc-file "$NETRC" \
      "ftp://$HOST$directory/" -o "$LISTING"; then
    if grep -E '\.nc\.gz$' "$LISTING" >/dev/null; then
      FOUND="$directory"
      break
    fi
  fi
done
[[ -n "$FOUND" ]] || fail "could not list an H60B current-month directory; set HSAF_FTP_REMOTE_DIR to the registered product path."

LATEST="$(grep -E '\.nc\.gz$' "$LISTING" | sed 's#^.*/##' | LC_ALL=C sort | tail -n 1)"
[[ -n "$LATEST" ]] || fail "H-SAF FTP directory contained no .nc.gz observations."
SOURCE_MARKER="$OUT/.latest-source"
if [[ -r "$SOURCE_MARKER" ]] && [[ "$(cat "$SOURCE_MARKER")" = "$LATEST" ]] && [[ -s "$OUT/latest.h60b.gz" ]]; then
  echo "H60B source unchanged ($LATEST); no download required."
  exit 0
fi

DOWNLOAD="$WORK/$LATEST"
curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
  --netrc-file "$NETRC" "ftp://$HOST$FOUND/$LATEST" -o "$DOWNLOAD"
[[ -s "$DOWNLOAD" ]] || fail "downloaded H60B product is empty."
"$DECODER" "$DOWNLOAD" "$OUT" 0.2
printf '%s\n' "$LATEST" > "$WORK/latest-source"
mv -f "$WORK/latest-source" "$SOURCE_MARKER"

# Keep the newest 20 timestamped archives plus the latest alias and metadata.
find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done

echo "H60B native refresh complete: $LATEST -> $OUT"
