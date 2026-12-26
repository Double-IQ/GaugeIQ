#!/usr/bin/env bash
set -euo pipefail

# Input: epoch<TAB>product-id rows. Output: cadence followed by four
# epoch<TAB>product-id rows, newest frame first.
input="${1:?Usage: select_cloud_sequence.sh products.tsv}"
[[ -r "$input" ]] || { echo "Cloud product list is unreadable." >&2; exit 2; }

declare -A product_by_epoch=()
epochs=()
while IFS=$'\t' read -r epoch product_id; do
  [[ "$epoch" =~ ^[0-9]+$ && -n "$product_id" ]] || continue
  if [[ -z "${product_by_epoch[$epoch]:-}" ]]; then
    product_by_epoch[$epoch]="$product_id"
    epochs+=("$epoch")
  fi
done < "$input"

(("${#epochs[@]}" > 0)) || { echo "No valid cloud products were supplied." >&2; exit 1; }
mapfile -t sorted_epochs < <(printf '%s\n' "${epochs[@]}" | sort -rn)

for cadence in 3600 1800; do
  for anchor in "${sorted_epochs[@]}"; do
    selected=()
    complete=1
    for offset in 0 1 2 3; do
      target=$((anchor - offset * cadence))
      product_id="${product_by_epoch[$target]:-}"
      if [[ -z "$product_id" ]]; then
        complete=0
        break
      fi
      selected+=("$target"$'\t'"$product_id")
    done
    if [[ "$complete" -eq 1 ]]; then
      printf '%s\n' "$cadence"
      printf '%s\n' "${selected[@]}"
      exit 0
    fi
  done
done

echo "Four complete MTG-FCI cloud products are not available at hourly or 30-minute cadence." >&2
exit 1
