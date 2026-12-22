#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT
ROOT="$TEMP_ROOT/GaugeIQ"
mkdir -p "$ROOT/cron" "$ROOT/config" "$ROOT/storage" \
  "$ROOT/tools/mtg-lightning/native/linux-x86_64/bin" \
  "$ROOT/tools/mtg-lightning/native/linux-x86_64/eumdac" \
  "$ROOT/tools/mtg-lightning" "$TEMP_ROOT/mock-bin"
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
if [[ "$1" = "-r" ]]; then
  if [[ -n "${GAUGEIQ_STATUS_PATH:-}" ]]; then
    mkdir -p "$(dirname "$GAUGEIQ_STATUS_PATH")"
    printf '{"status":"%s","stage":"%s","message":"%s"}\n' \
      "$GAUGEIQ_STATUS" "$GAUGEIQ_STAGE" "$GAUGEIQ_MESSAGE" > "$GAUGEIQ_STATUS_PATH"
  fi
  exit 0
fi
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

# The worker must publish validated output directly to the PHP API cache by default.
bash "$ROOT/cron/refresh-lightning-native-local.sh"
LIVE="$ROOT/storage/weather-map-cache/lightning"
test -s "$LIVE/latest.json"
test -s "$ROOT/storage/observed-feed-state/lightning-refresh.json"
grep -Fq 'auth' "$TEMP_ROOT/eumdac.log"
grep -Fq 'search -c EO:EUM:DAT:0691' "$TEMP_ROOT/eumdac.log"
grep -Fq -- '--limit 12' "$TEMP_ROOT/eumdac.log"
grep -Fq 'download -y --no-progress-bars' "$TEMP_ROOT/eumdac.log"
test "$(grep -c '^decoder-ran$' "$TEMP_ROOT/eumdac.log")" -eq 1
grep -Fq '"status":"online"' "$ROOT/storage/observed-feed-state/lightning-refresh.json"
grep -Fq '90 minutes ago' "$ROOT/cron/refresh-lightning-native-local.sh"

# Explicit staging mode must remain available for isolated validation.
GAUGEIQ_OBSERVED_FEEDS_TARGET=staging \
  bash "$ROOT/cron/refresh-lightning-native-local.sh"
test -s "$ROOT/storage/observed-feed-staging/lightning/latest.json"
test "$(grep -c '^decoder-ran

# A failed catalogue search must leave a stage-specific diagnostic, not a false ONLINE state.
if GAUGEIQ_TEST_FAIL_SEARCH=1 bash "$ROOT/cron/refresh-lightning-native-local.sh"; then
  echo "Expected the mocked EUMETSAT search failure to propagate." >&2
  exit 1
fi
grep -Fq '"status":"failed"' "$ROOT/storage/observed-feed-state/lightning-refresh.json"
grep -Fq '"stage":"product_search"' "$ROOT/storage/observed-feed-state/lightning-refresh.json"

echo "PASS: bounded 90-minute MTG-LI search, strict publisher freshness, success/failure diagnostics, EUMDAC auth/search/download, BODY decode, live default and explicit staging-cache selection."
 "$TEMP_ROOT/eumdac.log")" -eq 2

# A failed catalogue search must leave a stage-specific diagnostic, not a false ONLINE state.
if GAUGEIQ_TEST_FAIL_SEARCH=1 bash "$ROOT/cron/refresh-lightning-native-local.sh"; then
  echo "Expected the mocked EUMETSAT search failure to propagate." >&2
  exit 1
fi
grep -Fq '"status":"failed"' "$ROOT/storage/observed-feed-state/lightning-refresh.json"
grep -Fq '"stage":"product_search"' "$ROOT/storage/observed-feed-state/lightning-refresh.json"

echo "PASS: bounded 90-minute MTG-LI search, strict publisher freshness, success/failure diagnostics, EUMDAC auth/search/download, BODY decode, live default and explicit staging-cache selection."
