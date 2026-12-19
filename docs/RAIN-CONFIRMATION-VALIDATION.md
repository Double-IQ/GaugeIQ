# Rain Confirmation Validation Framework

## Status

This is a shadow-validation specification only. It does not change the live rainfall forecaster, dashboard classifications, alerts, or stored observations. The proposed weights must be tested against multiple real events before production use.

## Agreed evidence weighting

Use these provisional weights when combining evidence about whether rainfall occurred and how significant it was:

| Evidence source | Provisional weight |
| --- | ---: |
| ECMWF forecast guidance | 40% |
| GaugeIQ recorded rainfall | 40% |
| H60B satellite precipitation estimate | 20% |

These weights are evidence influence, not a formula for adding or averaging millimetres. Forecast amounts, observed interval totals, and satellite rates have different meanings and must not be mixed as if they were equivalent measurements.

### Roles and safeguards

- **ECMWF (40%) — meteorological guidance.** Helps establish whether rainfall was plausible at the location and time. A dry forecast should materially reduce confidence in a heavy-rain interpretation from H60B alone. ECMWF is not an observation and must never prove that rain occurred.
- **GaugeIQ recorded rainfall (40%) — occurrence and amount evidence.** This is the strongest evidence that rainfall was recorded. Preserve the provider, observation interval, timestamp, and whether the value is a direct gauge measurement or a gridded/model-derived observation. Do not describe Open-Meteo values as a physical local rain gauge.
- **H60B (20%) — satellite corroboration.** Supports the presence and spatial extent of precipitation. Retain native units, valid time, pixel quality, and sampling location. A low-quality or isolated pixel must not drive a high-intensity classification.

### Required disagreement behaviour

1. ECMWF dry + H60B heavy: flag disagreement; do not classify heavy rain from H60B alone.
2. ECMWF light + H60B heavy: favour a cautious/light assessment until recorded observations support more.
3. Recorded rainfall supports light rain: classify the recorded event as light even if H60B indicates heavy precipitation.
4. All three sources agree in time and location: raise corroboration confidence, but describe it as strong corroboration rather than proof.
5. Missing, stale, low-quality, or temporally mismatched evidence is marked unavailable/low-confidence; it is not silently treated as zero.

## Normalisation rules before scoring

- Convert timestamps to the monitored location's timezone for display, while retaining source timestamps and UTC offsets.
- Compare the same valid-time window and clearly distinguish forecast initialisation time from valid time.
- Respect publication delay: a run that was not available before the event cannot be counted as advance guidance. Later runs may be shown separately as retrospective guidance.
- Keep forecast accumulation (mm per forecast interval), recorded observation interval totals (mm), and H60B rate (mm/h) distinct. Only compare after converting to a common time interval with documented semantics.
- Apply the existing 0.2 mm/h wet threshold only where a genuine rate is available; do not apply it directly to interval totals.
- Treat H60B quality index as a quality indicator, not a probability or confidence percentage.
- Require temporal and spatial alignment. A single satellite pixel at one time is not representative of a whole six-hour period.

## Initial backtest case: East London, 5 December 2026

Location: GaugeIQ East London, latitude -32.986955, longitude 27.932527, timezone Africa/Johannesburg. Comparison window: 12:00–18:00 SAST (10:00–16:00 UTC).

### ECMWF archived single runs

| Run | Forecast precipitation total in available 12:00–18:00 hours | Forecast rain total |
| --- | ---: | ---: |
| Previous evening (4 Dec 18Z) | 0.90 mm | 0.70 mm |
| Overnight (5 Dec 00Z) | 1.30 mm | 0.90 mm |
| Morning (5 Dec 06Z) | 1.70 mm | 1.00 mm |
| Midday (5 Dec 12Z, later guidance) | 0.10 mm | 0.10 mm |

The midday run has no value at 14:00 and only provides the later available hours; it is retrospective guidance, not a complete pre-event forecast. The earlier runs forecast intermittent light precipitation, tapering off later in the afternoon.

### GaugeIQ stored rainfall observations

The six displayed hourly records were 0.03, 0.08, 0.10, 0.03, 0.00, and 0.00 mm, totalling 0.24 mm. The records identify Open-Meteo as the source (one later row identifies Open-Meteo Historical Weather). These are provider observation values for their stored intervals, not direct local rain-gauge measurements.

### H60B sample

At approximately 14:45 SAST (12:45 UTC), the decoded H60B value at the GaugeIQ coordinate was 0.0 mm/h and the pixel quality index was 31%. This is one sampled pixel/time, not a full-window satellite verdict.

### Provisional case assessment

**Light rainfall recorded; partial satellite disagreement; no support for a heavy-rain classification.**

ECMWF's earlier runs expected intermittent rain, while the recorded values show only a small amount. H60B's sampled value was zero, but its 31% quality and single-time/single-pixel scope prevent treating it as definitive. This case supports the safeguard that an H60B heavy-looking image must not independently produce a heavy-rain declaration. It does not, by itself, statistically validate the 40/40/20 weights.

## Validation ledger requirements

For each new real event, record:

- Location, coordinates, timezone, event window, and event description.
- Independent ground-truth quality (physical gauge, user report, provider observation, or unknown).
- ECMWF run initialisation, publication availability if known, lead time, valid-time values, and whether it was available before the event.
- GaugeIQ observation values, source, interval semantics, and ingestion/creation timestamps.
- H60B valid time, decoded value or categorical intensity, pixel/footprint location, quality index, and spatial coverage.
- Expected classification, observed classification, disagreement type, and confidence limitations.
- Whether the provisional weighting would have improved or worsened the classification compared with the current behaviour.

Do not tune weights against one event. Review a varied set of dry, trace, light, moderate, and heavy events, including false-positive satellite cases and missed-rain cases. Keep the live forecaster unchanged until the backtest set demonstrates that the shadow approach is more reliable.
