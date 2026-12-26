#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SOURCE="$ROOT/tools/h60b-inspect/native/decode_h60b.c"
OUTPUT="$ROOT/tools/h60b-home-server/bin/decode_h60b"

fail() { printf 'H60B native build failed: %s\n' "$*" >&2; exit 1; }

[[ -f "$SOURCE" ]] || fail "native H60B decoder source is missing: $SOURCE"
command -v cc >/dev/null 2>&1 || fail "C compiler missing; install build-essential."
command -v pkg-config >/dev/null 2>&1 || fail "pkg-config missing."
pkg-config --exists netcdf proj || fail "NetCDF/PROJ development packages missing; install libnetcdf-dev libproj-dev zlib1g-dev."

mkdir -p "$(dirname "$OUTPUT")"
cc -O2 -Wall -Wextra -Wno-unused-parameter \
  $(pkg-config --cflags netcdf proj) \
  "$SOURCE" -o "$OUTPUT" \
  $(pkg-config --libs netcdf proj) -lz -lm
chmod 0750 "$OUTPUT"
set +e
usage_output="$("$OUTPUT" 2>&1)"
usage_status=$?
set -e
[[ "$usage_status" -eq 2 && "$usage_output" == *"Usage:"* ]] || fail "compiled decoder did not start correctly."
printf 'Native H60B decoder built and ready: %s\n' "$OUTPUT"
