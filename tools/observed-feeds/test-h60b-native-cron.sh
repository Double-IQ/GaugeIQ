#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT
ROOT="$TEMP_ROOT/GaugeIQ"
REAL_PHP="$(command -v php)"
mkdir -p "$ROOT/cron" "$ROOT/config" "$ROOT/storage" "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin" "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data" "$ROOT/tools/h60b-inspect" "$ROOT/tools/h60b-relay" "$TEMP_ROOT/mock-bin"
cp "$SOURCE_ROOT/cron/refresh-h60b-native-local.sh" "$ROOT/cron/"
cp "$SOURCE_ROOT/tools/h60b-inspect/validate_native_grid.php" "$ROOT/tools/h60b-inspect/"
cp "$SOURCE_ROOT/tools/h60b-relay/select_source_files.php" "$ROOT/tools/h60b-relay/"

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
output=""
url=""
for ((i=1;i<=$#;i++)); do
  arg="${!i}"
  if [[ "$arg" = "-o" ]]; then j=$((i+1)); output="${!j}"; fi
  [[ "$arg" == https://* ]] && url="$arg"
done
[[ -n "$output" && -n "$url" ]]
if [[ "$url" == */manifest.json ]]; then
  cat > "$output" <<'JSON'
{"source":"H-SAF H60B original NetCDF","frames":[
{"time":"2026-12-22T09:00:00Z","source_file":"h60_20261222_0900_fdk.nc.gz"},
{"time":"2026-12-22T10:00:00Z","source_file":"h60_20261222_1000_fdk.nc.gz"},
{"time":"2026-12-22T11:00:00Z","source_file":"h60_20261222_1100_fdk.nc.gz"},
{"time":"2026-12-22T12:00:00Z","source_file":"h60_20261222_1200_fdk.nc.gz"},
{"time":"2026-12-22T12:30:00Z","source_file":"h60_20261222_1230_fdk.nc.gz"}]}
JSON
else
  if [[ -n "${GAUGEIQ_TEST_FAIL_STAMP:-}" && "$url" == *"$GAUGEIQ_TEST_FAIL_STAMP"* ]]; then
    echo "fixture HTTPS download failure" >&2
    exit 22
  fi
  printf 'netcdf-gzip-fixture' > "$output"
fi
CURL
chmod 0750 "$TEMP_ROOT/mock-bin/curl"

cat > "$TEMP_ROOT/mock-bin/php" <<PHP
#!/usr/bin/env bash
set -euo pipefail
if [[ "\$1" = "-r" ]]; then exit 0; fi
if [[ "\$1" == *select_source_files.php ]]; then exec "$REAL_PHP" "\$@"; fi
archive="\$2"; source_name="\$3"
[[ -s "\$archive" && "\$source_name" =~ _20261222_(0900|1000|1100|1200|1230)_ ]]
PHP
chmod 0750 "$TEMP_ROOT/mock-bin/php"

cat > "$ROOT/config/observed-feeds.env" <<EOF
GAUGEIQ_TEST_LOG='$TEMP_ROOT/decoder.log'
GAUGEIQ_PHP_BIN='$TEMP_ROOT/mock-bin/php'
EOF

export PATH="$TEMP_ROOT/mock-bin:$PATH"
export GAUGEIQ_OBSERVATION_FRAME_TIMES='2026-12-22T09:00:00Z,2026-12-22T10:00:00Z,2026-12-22T11:00:00Z,2026-12-22T12:00:00Z'
export GAUGEIQ_H60B_CANDIDATE_TIMES='2026-12-22T08:00:00Z,2026-12-22T08:15:00Z,2026-12-22T08:30:00Z,2026-12-22T08:45:00Z,2026-12-22T09:00:00Z,2026-12-22T09:15:00Z,2026-12-22T09:30:00Z,2026-12-22T09:45:00Z,2026-12-22T10:00:00Z,2026-12-22T10:15:00Z,2026-12-22T10:30:00Z,2026-12-22T10:45:00Z,2026-12-22T11:00:00Z,2026-12-22T11:15:00Z,2026-12-22T11:30:00Z,2026-12-22T11:45:00Z,2026-12-22T12:00:00Z,2026-12-22T12:15:00Z,2026-12-22T12:30:00Z,2026-12-22T12:45:00Z,2026-12-22T13:00:00Z'
bash "$ROOT/cron/refresh-h60b-native-local.sh"
test -x "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
OUT="$ROOT/storage/weather-map-cache/eumetsat/native/observations"
for stamp in 20261222T0900Z 20261222T1000Z 20261222T1100Z 20261222T1200Z 20261222T1230Z; do test -s "$OUT/$stamp.h60b.gz"; done
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 5

# Existing exact-time grids are validated and not decoded again.
bash "$ROOT/cron/refresh-h60b-native-local.sh"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 5

# Staging mode remains isolated from the live precipitation cache.
GAUGEIQ_OBSERVED_FEEDS_TARGET=staging bash "$ROOT/cron/refresh-h60b-native-local.sh"
for stamp in 20261222T0900Z 20261222T1000Z 20261222T1100Z 20261222T1200Z 20261222T1230Z; do
  test -s "$ROOT/storage/observed-feed-staging/h60b/$stamp.h60b.gz"
done
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 10

# A failed HTTPS source transfer is isolated; the other exact frames still publish.
rm -rf "$ROOT/storage/observed-feed-staging/h60b"
if GAUGEIQ_TEST_FAIL_STAMP='h60_20261222_1000' GAUGEIQ_OBSERVED_FEEDS_TARGET=staging \
    bash "$ROOT/cron/refresh-h60b-native-local.sh"; then
  echo "Expected the isolated HTTPS source transfer failure to be reported." >&2
  exit 1
fi
for stamp in 20261222T0900Z 20261222T1100Z 20261222T1200Z 20261222T1230Z; do
  test -s "$ROOT/storage/observed-feed-staging/h60b/$stamp.h60b.gz"
done
test ! -e "$ROOT/storage/observed-feed-staging/h60b/20261222T1000Z.h60b.gz"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 14

echo "PASS: H60B source-relay manifest, independent quarter-hour candidate downloads, local native decoding, and staging isolation."
