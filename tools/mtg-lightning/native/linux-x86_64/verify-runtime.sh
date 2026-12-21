#!/usr/bin/env bash
# Safe, non-production smoke test for the bundled GaugeIQ MTG-LI decoder.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BIN="$ROOT/bin/decode_lightning"
LIB="$ROOT/lib"

fail() { echo "FAIL: $*" >&2; exit 1; }

[ "$(uname -m)" = "x86_64" ] || fail "This runtime requires Linux x86_64."
[ -x "$BIN" ] || fail "Decoder missing or not executable: $BIN"
[ -d "$LIB" ] || fail "Bundled library directory is missing."
LD_LIBRARY_PATH="$LIB${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
export LD_LIBRARY_PATH

glibc="$(getconf GNU_LIBC_VERSION 2>/dev/null | awk '{print $2}')"
[ -n "$glibc" ] || fail "Could not determine the host glibc version."
if [ "$(printf '%s\n' 2.28 "$glibc" | sort -V | head -n1)" != "2.28" ]; then
  fail "Host glibc $glibc is older than the required 2.28."
fi

if command -v ldd >/dev/null 2>&1; then
  deps="$(ldd "$BIN" 2>&1 || true)"
  printf '%s\n' "$deps"
  if printf '%s\n' "$deps" | grep -q "not found"; then
    fail "A shared library dependency is missing."
  fi
fi

tmp="$(mktemp -d "${TMPDIR:-/tmp}/gaugeiq-native-check.XXXXXX")"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/input"

"$BIN" --input-dir "$tmp/input" --output "$tmp/output.json" --now-utc 2026-12-18T12:05:00Z
[ -s "$tmp/output.json" ] || fail "Decoder did not create its smoke-test JSON."
grep -q '"schema_version":1' "$tmp/output.json" || fail "Unexpected JSON schema."
grep -q '"count":0' "$tmp/output.json" || fail "Empty-input smoke test returned an unexpected detection count."
grep -q '"generated_at":"2026-12-18T12:05:00Z"' "$tmp/output.json" || fail "Deterministic clock check failed."

echo "PASS: native MTG-LI decoder runs on this cPanel host."
echo "This test used an empty temporary input directory; it did not touch production data or publisher files."
