#!/usr/bin/env bash
set -euo pipefail

SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TEMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TEMP_ROOT"' EXIT

TEST_ROOT="$TEMP_ROOT/GaugeIQ"
VENV_BIN="$TEMP_ROOT/venv/bin"
mkdir -p "$TEST_ROOT/cron" "$TEST_ROOT/config" "$TEST_ROOT/storage" "$TEST_ROOT/tools/observed-feeds" "$VENV_BIN"
cp "$SOURCE_ROOT/cron/refresh-h60b-local.sh" "$TEST_ROOT/cron/"
cp "$SOURCE_ROOT/cron/refresh-lightning-local.sh" "$TEST_ROOT/cron/"
cp "$SOURCE_ROOT/tools/observed-feeds/check-cpanel-runtime.sh" "$TEST_ROOT/tools/observed-feeds/"
mkdir -p "$TEST_ROOT/tools/mtg-lightning/native"
cp -a "$SOURCE_ROOT/tools/mtg-lightning/native/linux-x86_64" "$TEST_ROOT/tools/mtg-lightning/native/"
RUNTIME_OUTPUT="$(bash "$TEST_ROOT/tools/mtg-lightning/native/linux-x86_64/verify-runtime.sh" 2>&1)" || {
  printf '%s\\n' "$RUNTIME_OUTPUT" >&2
  echo "Packaged MTG-LI decoder smoke test failed in the CI host." >&2
  exit 24
}
printf '%s\\n' "$RUNTIME_OUTPUT" | grep -F "PASS: native MTG-LI decoder runs on this cPanel host." >/dev/null || {
  echo "Native decoder smoke test did not report success." >&2
  exit 25
}

cat > "$TEST_ROOT/config/observed-feeds.env" <<EOF
HSAF_FTP_USER='test-hsaf-user'
HSAF_FTP_PASSWORD='test-hsaf-password'
EUMDAC_USER='test-eumdac-user'
EUMDAC_PW='test-eumdac-password'
GAUGEIQ_PYTHON='$VENV_BIN/python'
GAUGEIQ_WEATHER_MAP_CACHE='$TEMP_ROOT/custom-weather-cache'
GAUGEIQ_TEST_LOG='$TEMP_ROOT/python-args.log'
GAUGEIQ_TEST_STARTED='$TEMP_ROOT/python-started'
EOF

cat > "$VENV_BIN/python" <<'PYTHON'
#!/usr/bin/env bash
set -euo pipefail
: "${HSAF_FTP_USER:?private H-SAF credentials were not exported}"
: "${HSAF_FTP_PASSWORD:?private H-SAF password were not exported}"
: "${EUMDAC_USER:?private EUMDAC credentials were not exported}"
: "${EUMDAC_PW:?private EUMDAC password were not exported}"
command -v eumdac >/dev/null 2>&1 || {
  echo "EUMDAC console script from the selected virtualenv is not on PATH." >&2
  exit 9
}
if [[ "${GAUGEIQ_TEST_HOLD:-0}" == "1" ]]; then
  : > "$GAUGEIQ_TEST_STARTED"
  sleep 2
fi
printf '%s\n' "$*" >> "$GAUGEIQ_TEST_LOG"
exit "${GAUGEIQ_TEST_EXIT:-0}"
PYTHON
cat > "$VENV_BIN/eumdac" <<'EUMDAC'
#!/usr/bin/env bash
exit 0
EUMDAC
chmod 0750 "$VENV_BIN/python" "$VENV_BIN/eumdac"

# Default invocation must write only to isolated staging, never the live PHP cache.
bash "$TEST_ROOT/cron/refresh-h60b-local.sh"
bash "$TEST_ROOT/cron/refresh-lightning-local.sh"
grep -F -- "--out $TEST_ROOT/storage/observed-feed-staging/h60b" "$TEMP_ROOT/python-args.log" >/dev/null || {
  echo "H60B worker did not default to its isolated staging directory." >&2
  exit 11
}
grep -F -- "--out $TEST_ROOT/storage/observed-feed-staging/lightning" "$TEMP_ROOT/python-args.log" >/dev/null || {
  echo "Lightning worker did not default to its isolated staging directory." >&2
  exit 12
}

# A concurrent invocation skips while the first owns the kernel lock.
GAUGEIQ_TEST_HOLD=1 bash "$TEST_ROOT/cron/refresh-h60b-local.sh" &
HOLDER_PID=$!
for attempt in {1..40}; do
  [[ -e "$TEMP_ROOT/python-started" ]] && break
  sleep 0.05
done
[[ -e "$TEMP_ROOT/python-started" ]] || { echo "Lock-holder worker did not start." >&2; exit 15; }
SECOND_OUTPUT="$(bash "$TEST_ROOT/cron/refresh-h60b-local.sh" 2>&1)"
printf '%s\n' "$SECOND_OUTPUT" | grep -F "another local refresh is already running" >/dev/null || {
  echo "Concurrent H60B worker did not skip on the held lock." >&2
  kill "$HOLDER_PID" 2>/dev/null || true
  exit 16
}
wait "$HOLDER_PID"
bash "$TEST_ROOT/cron/refresh-h60b-local.sh"

# Worker failures must remain failures; only flock's reserved 200 means busy.
for worker in refresh-h60b-local.sh refresh-lightning-local.sh; do
  if GAUGEIQ_TEST_EXIT=23 bash "$TEST_ROOT/cron/$worker"; then
    echo "$worker swallowed the worker's non-zero exit status." >&2
    exit 17
  else
    worker_status=$?
    [[ "$worker_status" -eq 23 ]] || {
      echo "$worker returned $worker_status instead of the worker's exit status 23." >&2
      exit 18
    }
  fi
done


# Live cache writes require an explicit target selection and must honor custom cache roots.
GAUGEIQ_OBSERVED_FEEDS_TARGET=live bash "$TEST_ROOT/cron/refresh-h60b-local.sh"
GAUGEIQ_OBSERVED_FEEDS_TARGET=live bash "$TEST_ROOT/cron/refresh-lightning-local.sh"
if ! DIAGNOSTIC_OUTPUT="$(bash "$TEST_ROOT/tools/observed-feeds/check-cpanel-runtime.sh" 2>&1)"; then
  printf '%s\n' "$DIAGNOSTIC_OUTPUT" >&2
  echo "Runtime diagnostic returned a failure in the isolated test environment." >&2
  exit 21
fi
printf '%s\n' "$DIAGNOSTIC_OUTPUT" | grep -F "Host architecture matches the packaged x86_64 MTG-LI decoder." >/dev/null || {
  echo "Diagnostic did not validate the packaged MTG-LI decoder architecture." >&2
  exit 19
}
printf '%s\n' "$DIAGNOSTIC_OUTPUT" | grep -F "Packaged MTG-LI native decoder exists and is executable." >/dev/null || {
  echo "Diagnostic did not find the packaged MTG-LI native decoder." >&2
  exit 20
}
printf '%s\n' "$DIAGNOSTIC_OUTPUT" | grep -F "Host glibc meets the native MTG-LI decoder minimum (2.28)." >/dev/null || {
  echo "Diagnostic did not validate the native decoder glibc minimum." >&2
  exit 22
}
printf '%s\n' "$DIAGNOSTIC_OUTPUT" | grep -F "MTG-LI native decoder shared-library dependencies resolve." >/dev/null || {
  echo "Diagnostic did not validate the native decoder shared libraries." >&2
  exit 23
}
printf '%s\n' "$DIAGNOSTIC_OUTPUT" | grep -F "Python interpreter found: $VENV_BIN/python" >/dev/null || {
  echo "Diagnostic did not select GAUGEIQ_PYTHON from the private environment file." >&2
  exit 10
}
grep -F -- "--out $TEMP_ROOT/custom-weather-cache/eumetsat/native/observations" "$TEMP_ROOT/python-args.log" >/dev/null || {
  echo "H60B worker ignored GAUGEIQ_WEATHER_MAP_CACHE in explicit live mode." >&2
  exit 13
}
grep -F -- "--out $TEMP_ROOT/custom-weather-cache/lightning" "$TEMP_ROOT/python-args.log" >/dev/null || {
  echo "Lightning worker ignored GAUGEIQ_WEATHER_MAP_CACHE in explicit live mode." >&2
  exit 14
}
printf 'PASS: staging defaults, explicit live opt-in, virtualenv selection, and crash-safe lock contention/release.\n'
