# MTG-FCI CLM native cloud processing

Target EUMETSAT collection: `EO:EUM:DAT:0678` (Data Tailor product `FCIL2CLM`).

The actual NetCDF4 product schema has been inspected using the authenticated EUMDAC CI validation workflow. The product contains:
- `cloud_state`: NetCDF enum with 0 = not processed, 1 = cloud-free, 2 = cloud-contaminated, 3 = cloud-filled/opaque, 4–8 = dust/ash/snow-or-ice classes, 9 = undefined.
- `quality_overall_processing`: NetCDF enum with 0 = not processed, 1 = good/high confidence, 2 = poor/restoral, 3 = poor/sunlight.
- `x` and `y`: 5568-element NC_SHORT scan-angle index axes. Apply their `scale_factor` and `add_offset` attributes; they are not latitude/longitude arrays.
- `mtg_geos_projection`: geostationary projection attributes including perspective height, ellipsoid axes, longitude origin and sweep axis.

## Native tools

- `inspect_fci_clm.c` prints NetCDF dimensions, attributes, enum definitions and categorical value counts. It is a validation utility.
- `decode_fci_cloud.c` reads the native enum grids and geostationary projection, maps requested Web Mercator tiles back to source pixels, and emits one byte per 1024×1024 pixel. Each output pixel uses a 3×3 sub-pixel majority sample of the finer FCI grid to reduce nearest-neighbour aliasing and speckled gaps without changing tile dimensions or source resolution:
  - `0`: invalid, not processed, or non-cloud class.
  - `1`: cloud-free pixel with any processed quality state (1–3).
  - `2`: cloud-contaminated or cloud-opaque pixel with any processed quality state (1–3).

Quality state 2 (restoral) and 3 (sunlight) are retained rather than erased. They
still contain processed cloud classifications; dropping them created transparent
gaps around areas where processing quality was downgraded. Only quality state 0
(not processed/corrupt) is excluded.

Decoder command:

```sh
decode_fci_cloud product.nc tile-list.txt output-directory
```

The tile list contains one `z x y` triple per line. Output files are written as `output-directory/z/x/y.bin`. The decoder requires NetCDF-C and PROJ; the cPanel runtime bundles both libraries and the PROJ database under `tools/mtg-cloud/native/linux-x86_64`.

## Acquisition and map integration

- `cron/refresh-cloud-native-local.sh` authenticates directly to EUMETSAT collection `EO:EUM:DAT:0678` using the existing private `EUMDAC_USER`/`EUMDAC_PW` credentials.
- It selects four exact hourly products where available, otherwise four 30-minute products; reuses cached validated products and downloads only missing/corrupt products.
- Each newly acquired product is decoded against a South Africa sentinel tile before the cloud catalogue is atomically published. Old products are pruned only after successful publication.
- `tools/mtg-cloud/publish_cloud_catalogue.php` publishes `storage/weather-map-cache/eumetsat/cloud/latest.json`.
- `cron/prefetch-eumetsat-observations.php` starts cloud and lightning workers concurrently, with separate EUMDAC client state directories, locks and status files. The frames API uses the FCI catalogue as the cloud frame clock, matches Natural Colour RGB within ten minutes, and matches optional WMS rainfall within one hour.
- The native decoder emits byte masks; `app/EumetsatCloudTileRenderer.php` converts them into the source PNG consumed by the existing cloud/RGB recolouring pipeline.
- The admin health endpoint reports cloud and lightning worker states separately.

## Build and verification status

The native decoder has passed a synthetic full-disk tile test and an authenticated real-product test against a downloaded 5568×5568 FCI CLM NetCDF product. The cPanel runtime build/vendor workflow is `.github/workflows/mtg-cloud-native-cpanel-build.yml`; it targets the AlmaLinux 8 / glibc 2.28 baseline and vendors the native binary, dependent libraries and PROJ database into the repository branch. The native AlmaLinux 8 build, RPATH/ABI checks and synthetic tile decoding have passed. The full diagnostic script still needs to be run on the target cPanel host, followed by a live worker run and Spectral-IQ visual verification before the map pipeline can be considered production-ready.

GitHub Actions is permitted for CI/build/release only; live EUMDAC acquisition and decoding run on GaugeIQ's own infrastructure.
