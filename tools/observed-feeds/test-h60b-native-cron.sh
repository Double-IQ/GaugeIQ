#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT
ROOT="$TEMP_ROOT/GaugeIQ"
mkdir -p "$ROOT/cron" "$ROOT/config" "$ROOT/storage" "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin" "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data" "$TEMP_ROOT/mock-bin"
cp "$SOURCE_ROOT/cron/refresh-h60b-native-local.sh" "$ROOT/cron/"
cp "$SOURCE_ROOT/tools/h60b-inspect/validate_native_grid.php" "$ROOT/tools/h60b-inspect/"

cat > "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b" <<'DECODER'
#!/usr/bin/env bash
set -euo pipefail
input="$1"; out="$2"; threshold="$3"
[[ -s "$input" && "$threshold" = "0.2" ]]
name="${input##*/}"
[[ "$name" =~ _([0-9]{8})_([0-9]{4})_ ]]
stamp="${BASH_REMATCH[1]}T${BASH_REMATCH[2]}Z"
mkdir -p "$out"
printf 'archive-fixture %s\n' "$stamp" > "$out/$stamp.h60b.gz"
printf 'decoder %s\n' "$stamp" >> "$GAUGEIQ_TEST_LOG"
DECODER
chmod 0640 "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
printf 'projdb-fixture\n' > "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data/proj.db"

cat > "$TEMP_ROOT/mock-bin/curl" <<'CURL'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" = "--version" ]]; then
  echo "curl 7.61.1 (x86_64-redhat-linux-gnu) libcurl/7.61.1"
  exit 0
fi
netrc=""
for ((i=1;i<=$#;i++)); do
  if [[ "${!i}" = "--netrc-file" ]]; then j=$((i+1)); netrc="${!j}"; fi
done
if [[ -n "$netrc" ]]; then
  grep -Fq 'machine ftphsaf.meteoam.it login fixture-user password fixture-password' "$netrc"
  ! grep -Fq '"fixture-user"' "$netrc"
fi
if [[ "${GAUGEIQ_TEST_FTP_DENIED:-0}" = "1" ]]; then
  echo "curl: (67) Access denied: 530" >&2
  exit 67
fi
if [[ "${GAUGEIQ_TEST_FTP_TIMEOUT:-0}" = "1" ]]; then
  echo "curl: (7) Failed to connect to ftphsaf.meteoam.it port 21: Connection timed out" >&2
  exit 7
fi
if [[ "${GAUGEIQ_TEST_FTP_BAD_PASV_IP:-0}" = "1" && "$*" != *"--ftp-skip-pasv-ip"* ]]; then
  echo "curl: (28) FTP data connection timed out using advertised PASV address" >&2
  exit 28
fi
if [[ "${GAUGEIQ_TEST_FTP_CWD_DENIED:-0}" = "1" ]]; then
  if [[ "$*" != *"--ftp-method nocwd"* || "${GAUGEIQ_TEST_FTP_NOCWD_DENIED:-0}" = "1" ]]; then
    echo "curl: (9) Server denied you to change to the given directory" >&2
    exit 9
  fi
fi
output=""
list_only=0
for ((i=1;i<=$#;i++)); do
  arg="${!i}"
  [[ "$arg" = "--list-only" ]] && list_only=1
  if [[ "$arg" = "-o" ]]; then j=$((i+1)); output="${!j}"; fi
done
[[ -n "$output" ]]
if [[ "$list_only" = "1" ]]; then
  printf '%s\n' \
    'H60B_20261222_0900_sample.nc.gz' \
    'H60B_20261222_1000_sample.nc.gz' \
    'H60B_20261222_1100_sample.nc.gz' \
    'H60B_20261222_1200_sample.nc.gz' \
    'H60B_20261222_1230_sample.nc.gz' > "$output"
  if [[ -n "${GAUGEIQ_TEST_OMIT_STAMP:-}" ]]; then
    grep -v "$GAUGEIQ_TEST_OMIT_STAMP" "$output" > "$output.filtered"
    mv "$output.filtered" "$output"
  fi
else
  if [[ -n "${GAUGEIQ_TEST_FAIL_STAMP:-}" && "$*" == *"$GAUGEIQ_TEST_FAIL_STAMP"* ]]; then
    echo "fixture download failure for $GAUGEIQ_TEST_FAIL_STAMP" >&2
    exit 22
  fi
  printf 'netcdf-gzip-fixture\n' > "$output"
fi
CURL
chmod 0750 "$TEMP_ROOT/mock-bin/curl"

cat > "$TEMP_ROOT/mock-bin/php" <<'PHP'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$1" = "-r" ]]; then exit 0; fi
archive="$2"; source_name="$3"
[[ -s "$archive" && "$source_name" =~ _20261222_(0900|1000|1100|1200)_ ]]
PHP
chmod 0750 "$TEMP_ROOT/mock-bin/php"

cat > "$ROOT/config/observed-feeds.env" <<EOF
HSAF_FTP_USER='fixture-user'
HSAF_FTP_PASSWORD='fixture-password'
HSAF_FTP_REMOTE_DIR='/fixture'
GAUGEIQ_TEST_LOG='$TEMP_ROOT/decoder.log'
GAUGEIQ_PHP_BIN='$TEMP_ROOT/mock-bin/php'
EOF

export PATH="$TEMP_ROOT/mock-bin:$PATH"
export GAUGEIQ_OBSERVATION_FRAME_TIMES='2026-12-22T09:00:00Z,2026-12-22T10:00:00Z,2026-12-22T11:00:00Z,2026-12-22T12:00:00Z'
bash "$ROOT/cron/refresh-h60b-native-local.sh"
test -x "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
OUT="$ROOT/storage/weather-map-cache/eumetsat/native/observations"
for stamp in 20261222T0900Z 20261222T1000Z 20261222T1100Z 20261222T1200Z; do test -s "$OUT/$stamp.h60b.gz"; done
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 4

# A second run verifies all exact frame archives and does not decode them again.
bash "$ROOT/cron/refresh-h60b-native-local.sh"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 4

# Explicit staging mode publishes the same four exact frames outside the live cache.
GAUGEIQ_OBSERVED_FEEDS_TARGET=staging bash "$ROOT/cron/refresh-h60b-native-local.sh"
for stamp in 20261222T0900Z 20261222T1000Z 20261222T1100Z 20261222T1200Z; do
  test -s "$ROOT/storage/observed-feed-staging/h60b/$stamp.h60b.gz"
done
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 8

# A missing exact product is an optional gap, not a reason to stop the
# other three frame downloads or fail cloud publication.
rm -rf "$ROOT/storage/observed-feed-staging/h60b"
GAUGEIQ_TEST_OMIT_STAMP='20261222_1000' GAUGEIQ_OBSERVED_FEEDS_TARGET=staging \
  bash "$ROOT/cron/refresh-h60b-native-local.sh"
for stamp in 20261222T0900Z 20261222T1100Z 20261222T1200Z; do
  test -s "$ROOT/storage/observed-feed-staging/h60b/$stamp.h60b.gz"
done
test ! -e "$ROOT/storage/observed-feed-staging/h60b/20261222T1000Z.h60b.gz"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 11

# A failed transfer for one exact timestamp must not prevent the other three
# scheduled observations from being downloaded, decoded and published.
rm -rf "$ROOT/storage/observed-feed-staging/h60b"
if GAUGEIQ_TEST_FAIL_STAMP='20261222_1000' GAUGEIQ_OBSERVED_FEEDS_TARGET=staging \
    bash "$ROOT/cron/refresh-h60b-native-local.sh"; then
  echo "Expected the worker to report the isolated transfer failure." >&2
  exit 1
fi
for stamp in 20261222T0900Z 20261222T1100Z 20261222T1200Z; do
  test -s "$ROOT/storage/observed-feed-staging/h60b/$stamp.h60b.gz"
done
test ! -e "$ROOT/storage/observed-feed-staging/h60b/20261222T1000Z.h60b.gz"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 14

# FTP 530 is an account-access failure, not a missing-directory condition.
if GAUGEIQ_TEST_FTP_DENIED=1 bash "$ROOT/cron/refresh-h60b-native-local.sh" >"$TEMP_ROOT/ftp-denied.log" 2>&1; then
  echo "Expected H-SAF FTP 530 denial to fail." >&2
  exit 1
fi
grep -Fq 'H-SAF FTP rejected account access (530)' "$TEMP_ROOT/ftp-denied.log"
! grep -Fq 'could not discover an H60B current-month directory' "$TEMP_ROOT/ftp-denied.log"

# A server that refuses CWD but permits full-path LIST should succeed through
# curl's no-CWD FTP method, with the fallback visible in the private log.
GAUGEIQ_TEST_FTP_CWD_DENIED=1 bash "$ROOT/cron/refresh-h60b-native-local.sh" >"$TEMP_ROOT/ftp-nocwd.log" 2>&1
grep -Fq 'retrying once with --ftp-method nocwd' "$TEMP_ROOT/ftp-nocwd.log"
grep -Fq 'succeeded using --ftp-method nocwd' "$TEMP_ROOT/ftp-nocwd.log"

# A broken/private PASV data address should retry passive mode while ignoring
# the address advertised by the server, before attempting active FTP.
GAUGEIQ_TEST_FTP_BAD_PASV_IP=1 GAUGEIQ_H60B_DIAGNOSTIC_ONLY=1 \
  bash "$ROOT/cron/refresh-h60b-native-local.sh" >"$TEMP_ROOT/ftp-skip-pasv-ip.log" 2>&1
grep -Fq 'retrying passive mode with --ftp-skip-pasv-ip' "$TEMP_ROOT/ftp-skip-pasv-ip.log"
grep -Fq 'succeeded using --ftp-skip-pasv-ip' "$TEMP_ROOT/ftp-skip-pasv-ip.log"

# If both directory methods are refused, report the exact operation and path.
if GAUGEIQ_TEST_FTP_CWD_DENIED=1 GAUGEIQ_TEST_FTP_NOCWD_DENIED=1 \
    bash "$ROOT/cron/refresh-h60b-native-local.sh" >"$TEMP_ROOT/ftp-cwd-denied.log" 2>&1; then
  echo "Expected persistent FTP directory denial to fail." >&2
  exit 1
fi
grep -Fq 'H60B FTP directory failure: curl exit 9' "$TEMP_ROOT/ftp-cwd-denied.log"
grep -Fq 'directory listing for /fixture' "$TEMP_ROOT/ftp-cwd-denied.log"

# A port-21 timeout is reported as a connectivity problem, not a bad password.
if GAUGEIQ_TEST_FTP_TIMEOUT=1 bash "$ROOT/cron/refresh-h60b-native-local.sh" >"$TEMP_ROOT/ftp-timeout.log" 2>&1; then
  echo "Expected FTP connection timeout to fail." >&2
  exit 1
fi
grep -Fq 'H60B FTP connectivity failure: curl exit 7' "$TEMP_ROOT/ftp-timeout.log"
grep -Fq 'ftphsaf.meteoam.it:21' "$TEMP_ROOT/ftp-timeout.log"

echo "PASS: H60B exact-frame acquisition, FTP 530/CWD/connectivity diagnostics, and no-CWD fallback."
