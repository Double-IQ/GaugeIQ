# MTG-FCI CLM native cloud processing

Target EUMETSAT collection: `EO:EUM:DAT:0678` (Data Tailor product `FCIL2CLM`).

The actual NetCDF4 product schema has been inspected using the authenticated EUMDAC CI validation workflow. The product contains:
- `cloud_state`: NetCDF enum with 0 = not processed, 1 = cloud-free, 2 = cloud-contaminated, 3 = cloud-filled/opaque, 4–8 = dust/ash/snow-or-ice classes, 9 = undefined.
- `quality_overall_processing`: NetCDF enum with 0 = not processed, 1 = good/high confidence, 2 = poor/restoral, 3 = poor/sunlight.
- `x` and `y`: 5568-element NC_SHORT scan-angle index axes. Apply their `scale_factor` and `add_offset` attributes; they are not latitude/longitude arrays.
- `mtg_geos_projection`: geostationary projection attributes including perspective height, ellipsoid axes, longitude origin and sweep axis.

## Native tools

- `inspect_fci_clm.c` prints NetCDF dimensions, attributes, enum definitions and categorical value counts. It is a validation utility.
- `decode_fci_cloud.c` reads the native enum grids and geostationary projection, maps requested Web Mercator tiles back to source pixels, and emits one byte per 1024×1024 pixel:
  - `0`: invalid, not processed, non-cloud class or non-good quality.
  - `1`: good-quality cloud-free pixel.
  - `2`: good-quality cloud-contaminated or cloud-opaque pixel.

Decoder command:

```sh
decode_fci_cloud product.nc tile-list.txt output-directory
```

The tile list contains one `z x y` triple per line. Output files are written as `output-directory/z/x/y.bin`. The decoder requires NetCDF-C and PROJ; the cPanel-compatible runtime must vendor both libraries and the PROJ database.

## Integration status

The native decoder and synthetic/real-product validation are being built and tested in CI. The production EUMDAC cloud acquisition worker, cPanel runtime packaging, PHP mask-to-PNG adapter, prefetch integration, published cloud catalogue and independent cloud health reporting are not complete yet. Do not schedule or deploy this decoder until those pieces and the real-product tile tests pass.

The cloud worker must run independently of rainfall and lightning, publish atomically, and preserve the last-good cloud product and tiles on failure. GitHub Actions is permitted for CI/build/release only; live EUMDAC acquisition and decoding must run on GaugeIQ's own infrastructure.
