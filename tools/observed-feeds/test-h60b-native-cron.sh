#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT
ROOT="$TEMP_ROOT/GaugeIQ"
mkdir -p "$ROOT/cron" "$ROOT/config" "$ROOT/storage" "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin" "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data" "$TEMP_ROOT/mock-bin"
cp "$SOURCE_ROOT/cron/refresh-h60b-native-local.sh" "$ROOT/cron/"
cp "$SOURCE_ROOT/tools/h60b-inspect/native/decode_h60b.c" "$ROOT/tools/h60b-inspect/native/"
mkdir -p "$ROOT/tools/h60b-inspect"
cp "$SOURCE_ROOT/tools/h60b-inspect/validate_native_grid.php" "$ROOT/tools/h60b-inspect/"
cat > "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b" <<'DECODER'
#!/usr/bin/env bash
set -euo pipefail
input="$1"; out="$2"; threshold="$3"
[[ -s "$input" && "$threshold" = "0.2" ]]
mkdir -p "$out"
printf 'archive-fixture\n' > "$out/20261222T1200Z.h60b.gz"
cp "$out/20261222T1200Z.h60b.gz" "$out/latest.h60b.gz"
printf '{"observation_time":"2026-12-22T12:00:00Z"}\n' > "$out/latest.json"
printf 'decoder-ran\n' >> "$GAUGEIQ_TEST_LOG"
DECODER
chmod 0750 "$ROOT/tools/h60b-inspect/native/linux-x86_64/bin/decode_h60b"
printf 'projdb-fixture\n' > "$ROOT/tools/h60b-inspect/native/linux-x86_64/proj-data/proj.db"

cat > "$TEMP_ROOT/mock-bin/curl" <<'CURL'
#!/usr/bin/env bash
set -euo pipefail
output=""
list_only=0
for ((i=1;i<=$#;i++)); do
  arg="${!i}"
  [[ "$arg" = "--list-only" ]] && list_only=1
  if [[ "$arg" = "-o" ]]; then
    j=$((i+1)); output="${!j}"
  fi
done
[[ -n "$output" ]]
if [[ "$list_only" = "1" ]]; then
  printf '%s\n' 'H60B_20261222_1100_sample.nc.gz' 'H60B_20261222_1200_sample.nc.gz' > "$output"
else
  printf 'netcdf-gzip-fixture\n' > "$output"
fi
CURL
chmod 0750 "$TEMP_ROOT/mock-bin/curl"

cat > "$TEMP_ROOT/mock-bin/php" <<'PHP'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$1" = "-r" ]]; then exit 0; fi
archive="$2"
source_name="$3"
[[ -s "$archive" && "$source_name" = "H60B_20261222_1200_sample.nc.gz" ]]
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
bash "$ROOT/cron/refresh-h60b-native-local.sh"
OUT="$ROOT/storage/observed-feed-staging/h60b"
test -s "$OUT/latest.h60b.gz"
test -s "$OUT/latest.json"
grep -Fxq 'H60B_20261222_1200_sample.nc.gz' "$OUT/.latest-source"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 1

# An unchanged source must not be downloaded or decoded again.
bash "$ROOT/cron/refresh-h60b-native-local.sh"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 1

# Live mode must use the same configured cache root as PHP.
GAUGEIQ_OBSERVED_FEEDS_TARGET=live GAUGEIQ_WEATHER_MAP_CACHE="$TEMP_ROOT/custom-cache" \
  bash "$ROOT/cron/refresh-h60b-native-local.sh"
test -s "$TEMP_ROOT/custom-cache/eumetsat/native/observations/latest.h60b.gz"
test "$(wc -l < "$TEMP_ROOT/decoder.log")" -eq 2

echo "PASS: native H60B cron wrapper, private credentials, unchanged-source skip, staging default, and explicit live cache."
