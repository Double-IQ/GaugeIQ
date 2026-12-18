# MTG-LI Lightning decoder

This folder contains the deterministic NetCDF decoder for the GaugeIQ observed-lightning layer.

## Product contract

- EUMETSAT collection: `EO:EUM:DAT:0691` (LI Level 2 Lightning Flashes).
- Input: BODY-chunk NetCDF-4 files containing the `flashes` group.
- Required variables: `flash_time`, `latitude`, `longitude`.
- Optional fields: `flash_id`, `radiance`, `number_of_events`, `number_of_groups`, `flash_duration`.
- `flash_time` is UTC seconds since 2000-01-01.
- Coordinates use the NetCDF scale/offset metadata; netCDF4 auto-scaling is deliberately enabled.
- Output is a compact JSON list restricted to the latest 30 minutes.

EUMETSAT's format specification defines the flash coordinate and time variables. The generic MTG format defines latitude/longitude as geodetic coordinates. The published L2 flash positions are weighted averages of contributing event positions.

## Local validation

```sh
python -m pip install netCDF4 numpy
python tools/mtg-lightning/test_decode_lightning.py
python tools/mtg-lightning/decode_lightning.py --input-dir ./sample --output ./latest.json
```

## Integration status

The decoder is intentionally isolated from product acquisition. EUMDAC 4.0 has moved to API v2 OAuth2 and uses EUMDAC_USER/EUMDAC_PW environment variables. Before adding a scheduled downloader, we must test its exact search/download behavior and BODY file naming against a real authenticated sample. No credentials belong in this repository or in the browser.

The published JSON is not yet a live feed and must not be exposed as one until the authenticated acquisition workflow has passed an end-to-end test.
