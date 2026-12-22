#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT
ROOT="$TEMP_ROOT/GaugeIQ"
mkdir -p "$ROOT/cron" "$ROOT/config" "$ROOT/storage" "$ROOT/tools/mtg-lightning/native/linux-x86_64/bin" "$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac" "$ROOT/tools/mtg-lightning" "$TEMP_ROOT/mock-bin"
cp "$SOURCE_ROOT/cron/refresh-lightning-native-local.sh" "$ROOT/cron/"
cp "$SOURCE_ROOT/tools/mtg-lightning/extract_product_archives.php" "$ROOT/tools/mtg-lightning/"
cp "$SOURCE_ROOT/tools/mtg-lightning/publish_local.php" "$ROOT/tools/mtg-lightning/"

cat > "$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac/eumdac" <<'EUMDAC'
#!/usr/bin/env bash
set -euo pipefail
: "${EUMDAC_USER:?EUMDAC user missing}"
: "${EUMDAC_PW:?EUMDAC password missing}"
: "${EUMDAC_HOME:?private EUMDAC home missing}"
printf '%s\n' "$*" >> "$GAUGEIQ_TEST_LOG"
case "$1" in
  auth) exit 0 ;;
  search) printf '%s\n' 'MTG-LI-FIXTURE-PRODUCT-001' ;;
  download)
    output=""
    while (($#)); do
      if [[ "$1" = "-o" ]]; then output="$2"; shift 2; else shift; fi
    done
    [[ -n "$output" ]]
    mkdir -p "$output"
    printf 'fixture-archive\n' > "$output/product.zip"
    ;;
  *) exit 4 ;;
esac
EUMDAC
chmod 0750 "$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac/eumdac"

cat > "$ROOT/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning" <<'DECODER'
#!/usr/bin/env bash
set -euo pipefail
input=""; output=""
while (($#)); do
  case "$1" in
    --input-dir) input="$2"; shift 2 ;;
    --output) output="$2"; shift 2 ;;
    *) shift ;;
  esac
done
[[ -n "$input" && -n "$output" ]]
find "$input" -type f -iname '*BODY*.nc' | grep -q .
printf '{"schema_version":1,"generated_at":"2026-12-22T12:00:00Z","source_coverage_start":"2026-12-22T11:30:00Z","source_coverage_end":"2026-12-22T11:55:00Z","count":0,"detections":[]}\n' > "$output"
printf 'decoder-ran\n' >> "$GAUGEIQ_TEST_LOG"
DECODER
chmod 0750 "$ROOT/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning"

cat > "$TEMP_ROOT/mock-bin/php" <<'PHP'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$1" = "-r" ]]; then exit 0; fi
script="$1"; shift
case "$script" in
  */extract_product_archives.php)
    mkdir -p "$2/BODY"
    printf 'netcdf-fixture\n' > "$2/BODY/chunk-BODY.nc"
    ;;
  */publish_local.php)
    mkdir -p "$2"
    cp "$1" "$2/latest.json"
    ;;
  *) exit 9 ;;
esac
PHP
chmod 0750 "$TEMP_ROOT/mock-bin/php"

cat > "$ROOT/config/observed-feeds.env" <<EOF
EUMDAC_USER='fixture-user'
EUMDAC_PW='fixture-password'
GAUGEIQ_PHP_BIN='$TEMP_ROOT/mock-bin/php'
GAUGEIQ_TEST_LOG='$TEMP_ROOT/eumdac.log'
EOF

# Native worker must default to isolated staging and use the packaged EUMDAC CLI.
bash "$ROOT/cron/refresh-lightning-native-local.sh"
STAGING="$ROOT/storage/observed-feed-staging/lightning"
test -s "$STAGING/latest.json"
grep -Fq 'auth' "$TEMP_ROOT/eumdac.log"
grep -Fq 'search -c EO:EUM:DAT:0691' "$TEMP_ROOT/eumdac.log"
grep -Fq 'download -y --no-progress-bars' "$TEMP_ROOT/eumdac.log"
test "$(grep -c '^decoder-ran

# Live mode must honour the PHP cache root override.
GAUGEIQ_OBSERVED_FEEDS_TARGET=live GAUGEIQ_WEATHER_MAP_CACHE="$TEMP_ROOT/custom-cache" \
  bash "$ROOT/cron/refresh-lightning-native-local.sh"
test -s "$TEMP_ROOT/custom-cache/lightning/latest.json"
test "$(grep -c '^decoder-ran

echo "PASS: Python-free MTG-LI cron orchestration, EUMDAC auth/search/download, BODY decode and explicit live-cache selection."
 "$TEMP_ROOT/eumdac.log")" -eq 1

# Live mode must honour the PHP cache root override.
GAUGEIQ_OBSERVED_FEEDS_TARGET=live GAUGEIQ_WEATHER_MAP_CACHE="$TEMP_ROOT/custom-cache" \
  bash "$ROOT/cron/refresh-lightning-native-local.sh"
test -s "$TEMP_ROOT/custom-cache/lightning/latest.json"
test "$(grep -c '^decoder-ran$' "$TEMP_ROOT/eumdac.log")" -eq 0

echo "PASS: Python-free MTG-LI cron orchestration, EUMDAC auth/search/download, BODY decode and explicit live-cache selection."
 "$TEMP_ROOT/eumdac.log")" -eq 2

echo "PASS: Python-free MTG-LI cron orchestration, EUMDAC auth/search/download, BODY decode and explicit live-cache selection."
 "$TEMP_ROOT/eumdac.log")" -eq 1

# Live mode must honour the PHP cache root override.
GAUGEIQ_OBSERVED_FEEDS_TARGET=live GAUGEIQ_WEATHER_MAP_CACHE="$TEMP_ROOT/custom-cache" \
  bash "$ROOT/cron/refresh-lightning-native-local.sh"
test -s "$TEMP_ROOT/custom-cache/lightning/latest.json"
test "$(grep -c '^decoder-ran$' "$TEMP_ROOT/eumdac.log")" -eq 0

echo "PASS: Python-free MTG-LI cron orchestration, EUMDAC auth/search/download, BODY decode and explicit live-cache selection."
