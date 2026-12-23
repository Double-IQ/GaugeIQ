#!/usr/bin/env bash
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOCK_DIR="$ROOT/storage/locks"
LOG_DIR="$ROOT/storage/logs"
STATE="$LOCK_DIR/hsaf-ftp-diagnostic-state.json"
LOG="$LOG_DIR/hsaf-ftp-diagnostic.log"
mkdir -p "$LOCK_DIR" "$LOG_DIR"
exec 9>"$LOCK_DIR/hsaf-ftp-diagnostic-runner.lock"
if ! flock -n 9; then exit 0; fi
write_state() {
  local status="$1" exit_code="$2" finished="$3"
  local tmp="$STATE.tmp.$$"
  printf '{"status":"%s","exit_code":%s,"started_at":"%s","finished_at":"%s"}\n' "$status" "$exit_code" "$STARTED" "$finished" > "$tmp"
  mv -f "$tmp" "$STATE"
}
STARTED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
write_state running null ""
{
  printf '[%s] H-SAF FTP diagnostic started.\n' "$STARTED"
  GAUGEIQ_H60B_DIAGNOSTIC_ONLY=1 /bin/bash "$ROOT/cron/refresh-h60b-native-local.sh"
} > "$LOG" 2>&1
RESULT=$?
if [[ "$RESULT" -eq 0 ]] && ! grep -q 'H-SAF FTP TEST: SUCCESS' "$LOG"; then RESULT=1; fi
FINISHED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
if [[ "$RESULT" -eq 0 ]]; then write_state success "$RESULT" "$FINISHED"; else write_state failed "$RESULT" "$FINISHED"; fi
exit 0
