#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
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
[[ -x "$DECODER" ]] || fail "packaged native H60B decoder is missing or not executable."
[[ -s "$PROJ_LIB/proj.db" ]] || fail "bundled PROJ datum database is missing."
command -v curl >/dev/null 2>&1 || fail "curl is required for authenticated H-SAF FTP acquisition."
command -v flock >/dev/null 2>&1 || fail "flock is required for crash-safe worker locking."

PHP_BIN="${GAUGEIQ_PHP_BIN:-/opt/cpanel/ea-php84/root/usr/bin/php}"
[[ -x "$PHP_BIN" ]] || PHP_BIN="$(command -v php || true)"
[[ -n "$PHP_BIN" && -x "$PHP_BIN" ]] || fail "PHP CLI is required to validate native H60B archives."
"$PHP_BIN" -r 'exit(extension_loaded("zlib") ? 0 : 1);' || fail "PHP zlib extension is required to validate native H60B archives."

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
if [[ "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *$'\n'* || "$HSAF_FTP_USER$HSAF_FTP_PASSWORD" == *$'\r'* ]]; then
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

list_remote_dir() {
  local directory="$1" destination="$2"
  curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 3 \
    --list-only --netrc-file "$NETRC" "ftp://$HOST${directory%/}/" -o "$destination"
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
  # Discover the registered current-month folder if the account exposes a different tree.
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
                    FOUND="$candidate"
                    break 3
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

LATEST="$(grep -E '\.nc\.gz$' "$LISTING" | sed 's#^.*/##' | LC_ALL=C sort | tail -n 1)"
[[ -n "$LATEST" && "$LATEST" != */* ]] || fail "H-SAF FTP directory contained no valid .nc.gz observation filename."
if [[ "$LATEST" =~ _([0-9]{8})_([0-9]{4})_ ]]; then
  OBSERVATION_STAMP="${BASH_REMATCH[1]}T${BASH_REMATCH[2]}Z"
else
  fail "H-SAF filename does not contain a valid UTC observation timestamp."
fi

ARCHIVE="$OUT/$OBSERVATION_STAMP.h60b.gz"
SOURCE_MARKER="$OUT/.latest-source"
VALIDATOR="$ROOT/tools/h60b-inspect/validate_native_grid.php"
[[ -f "$VALIDATOR" ]] || fail "H60B archive validator is missing."
if [[ -r "$SOURCE_MARKER" ]] && [[ "$(cat "$SOURCE_MARKER")" = "$LATEST" ]] &&
   "$PHP_BIN" "$VALIDATOR" "$ARCHIVE" "$LATEST" >/dev/null 2>&1; then
  echo "H60B source unchanged and local archive verified ($LATEST); no download required."
  exit 0
fi

DOWNLOAD="$WORK/$LATEST"
curl --silent --show-error --fail --ftp-pasv --retry 2 --retry-delay 5 \
  --netrc-file "$NETRC" "ftp://$HOST$FOUND/$LATEST" -o "$DOWNLOAD"
[[ -s "$DOWNLOAD" ]] || fail "downloaded H60B product is empty."
"$DECODER" "$DOWNLOAD" "$OUT" 0.2
"$PHP_BIN" "$VALIDATOR" "$ARCHIVE" "$LATEST"

printf '%s\n' "$LATEST" > "$WORK/latest-source"
mv -f "$WORK/latest-source" "$SOURCE_MARKER"

find "$OUT" -maxdepth 1 -type f -name '????????T????Z.h60b.gz' -printf '%f\n' \
  | LC_ALL=C sort -r | tail -n +21 | while IFS= read -r old; do rm -f -- "$OUT/$old"; done

echo "H60B native refresh complete: $LATEST -> $OUT"
