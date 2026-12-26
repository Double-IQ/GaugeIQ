#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SELECTOR="$ROOT/tools/mtg-cloud/select_cloud_sequence.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# A newer irregular product must not hide the latest complete hourly run.
cat > "$WORK/hourly.tsv" <<'EOF'
1798280400 newest-irregular
1798275600 hourly-13
1798272000 hourly-12
1798268400 hourly-11
1798264800 hourly-10
1798263000 unrelated
EOF
bash "$SELECTOR" "$WORK/hourly.tsv" > "$WORK/result"
[[ "$(sed -n '1p' "$WORK/result")" == "3600" ]]
[[ "$(sed -n '2p' "$WORK/result")" == $'1798275600\thourly-13' ]]
[[ "$(sed -n '5p' "$WORK/result")" == $'1798264800\thourly-10' ]]

# If no four-frame hourly run exists, use the newest complete 30-minute run.
cat > "$WORK/half-hourly.tsv" <<'EOF'
1798280400 half-newest
1798278600 half-1
1798276800 half-2
1798275000 half-3
1798273200 half-4
1798269600 gap
EOF
bash "$SELECTOR" "$WORK/half-hourly.tsv" > "$WORK/result"
[[ "$(sed -n '1p' "$WORK/result")" == "1800" ]]
[[ "$(sed -n '2p' "$WORK/result")" == $'1798280400\thalf-newest' ]]
[[ "$(sed -n '5p' "$WORK/result")" == $'1798275000\thalf-3' ]]

# No complete sequence must fail without emitting a partial selection.
cat > "$WORK/incomplete.tsv" <<'EOF'
1798280400 only-1
1798276800 only-2
1798273200 only-3
EOF
if bash "$SELECTOR" "$WORK/incomplete.tsv" > "$WORK/result" 2>/dev/null; then
  echo "Incomplete cloud sequence was incorrectly accepted." >&2
  exit 1
fi
[[ ! -s "$WORK/result" ]]
echo "MTG-FCI newest-complete cloud sequence selection checks passed."
