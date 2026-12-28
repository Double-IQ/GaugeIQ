# GaugeIQ Help Centre — UI inventory (initial)

Status: implementation inventory, not yet a published user guide.

This document records the visible pages and controls confirmed in the current `main` source. User-facing explanations must be written only after each control's behaviour has been checked in its linked JavaScript/PHP and, where practical, against the deployed application with Spectral-IQ.

## Entry points and pages

| Help Centre | `/help.php` | Searchable, expandable user-guide articles linked from the dashboard header |
| Area | Current route | Verified visible purpose |
|---|---|---|
| Main dashboard | `/` (`public/index.php`) | Current conditions, weather dashboard cards, satellite map, Moon & Tide, volatility/conditions and history |
| Forecast | `/forecast.php` | Seven-day and hourly forecast detail |
| Alerts | `/alerts.php` | Alert rules, comparison window, WVI threshold, push-device testing/removal, daily forecast alerts and ECMWF rainfall outlook alerts |
| Administration | `/admin.php` | Admin landing page and links to service status, alerts, location/history, software updates, system logs, Formula Console and appearance |
| Location & history | `/location-history.php` | Location name/coordinates, device location, second location and historical weather data |
| Software updates | `/admin-updates.php` | Application update management |
| System logs | `/logs.php` | Select, view and refresh application log files |
| Formula Console | `/formula-console.php` and `/formulas.php` | Explain, edit, save and reset dashboard formula parameters |
| Satellite stream | `/satellite.php` | MeteoSat-12 live satellite stream |
| Weather map appearance | `/weather-map/appearance.php` | Base map theme/view, smoothing/interpolation, precipitation and cloud appearance |
| Map test/appearance routes | `/weather-map-test/` and `/weather-map-test/appearance.php` | Test interface; keep separate from production-user instructions unless confirmed as user-facing |

Some pages require an authenticated administrator. The Help Centre must explain access requirements without exposing administrative actions to unauthorised users.

## Main dashboard inventory

### Header and location
- GaugeIQ brand/header.
- Admin button (`#gaugeiqMenuButton`) opens administration.
- Optional location switcher when a second monitoring location is enabled.

### Dashboard cards and visualisations
- Current weather and observation summary.
- Seven-day forecast preview card linking to `/forecast.php`.
- Wind telemetry and compass toggle (`#windCompassButton`).
- Wind-card compact/minimise control (`#windCardCompactToggle`).
- Satellite observation map (`#weatherMapView`).
- Moon / lunar tracking card, including phase, illumination, lunar age, estimated distance, next full moon, solar window, Earth–Moon tracker and time scrubber (`#mthTimeScrubber`).
- Tide card, including high/low water, tide-height graph and marine-model wave visualisation. The interface explicitly distinguishes model-driven wave motion from physical buoy measurements and states that tide predictions are not for navigation.
- Weather Volatility Index (WVI) card and its compact control.
- Conditions Trend card, its More Info control and compact control.
- Historical graphs with 6-hour, 24-hour, 48-hour, 7-day and 30-day range buttons.

### Satellite map controls
- Lightning layer toggle (`#weatherMapLightningToggle`).
- Precipitation layer toggle (`#weatherMapPrecipitationToggle`).
- Map server status (`#map-server-status`).
- Lightning feed health indicator (`#weatherMapLightningHealth`).
- Feed delay and displayed-frame indicators (`#weatherMapFeedDelay`, `#weatherMapDisplayedFrame`).
- Cloud/rain/lightning prefetch status strip (`#weatherMapPrefetchStrip`).
- Expand/collapse control for “Understanding the Layers” (`#weatherMapLayersToggle`).
- Expand/collapse control for “Credits & Data Sources” (`#weatherMapCreditsToggle`).

The dashboard's existing “Understanding the Layers” content is a useful starting point, but it must be reconciled with the current production feed architecture before being reused verbatim. In particular, old H60B rainfall-source wording must not be repeated unless current code and deployed behaviour confirm it.

## Help Centre article groups

1. **Getting started**
   - Dashboard layout, location selection, navigation and status indicators.
2. **Current conditions**
   - Temperature, feels-like, humidity, dew point, pressure, wind, rainfall and condition summaries.
3. **Forecasts**
   - Seven-day view, hourly detail, probability versus amount, wind/gusts, UV and forecast uncertainty.
4. **Satellite and weather map**
   - Map navigation, cloud imagery, precipitation estimates, lightning detections, timestamps, frame animation, feed delay, legends and data-source caveats.
5. **Radar and nowcasting**
   - Publish only after the feature and its controls are present in the deployed UI and verified.
6. **Moon, sun and tides**
   - Lunar phase, illumination, solar times, tide predictions, chart datum, wave model and limitations.
7. **Weather analysis**
   - WVI, Conditions Trend, historical graphs and time-range controls.
8. **Alerts and notifications**
   - Alert rules, thresholds, comparison windows, device registration/testing, daily forecast notifications and ECMWF rainfall outlook alerts.
9. **Locations and history**
   - Current/second location, device location permission, coordinates and historical data.
10. **Administration**
    - Climate monitor, official service status, service alerts, configuration, updates, logs, Formula Console and appearance settings.

## Walkthrough candidates

Start with short, optional tours:
- Dashboard orientation.
- Switching monitoring locations (only when the switcher is enabled).
- Satellite map: lightning and precipitation toggles, feed status, frame timestamp and layer legend.
- Forecast: opening a day and reading hourly details.
- Alerts: creating/configuring an alert and saving forecast-notification preferences.
- Location management: setting coordinates and using device location.
- Map appearance: theme, projection/view, interpolation and layer opacity.

Tours must use stable, unique selectors, verify the target is visible before showing a step, support next/back/close, Escape-key dismissal, focus management and narrow-screen positioning. A missing target must stop the tour safely and be reported by tests/Spectral-IQ.

## Spectral-IQ verification requirements

- Use the GaugeIQ-specific profile in this repository and keep it aligned with the current application.
- Verify the actual deployed page, screenshots, navigation targets, and control visibility before writing or marking an article as verified.
- Keep interaction checks read-only unless a test explicitly uses a safe disposable setting or test fixture.
- A motion PASS means the selected region changed; it does not prove source freshness.
- Feed/source freshness and product attribution require separate timestamp/API assertions.
- Never use the old standalone Spectral-IQ profile as authoritative without reconciling its stale H60B NetCDF rainfall assumptions against the current GaugeIQ architecture.
- Keep checks targeted and explicitly triggered; do not introduce continuous polling or a new runtime dependency.

## Acceptance checklist

- [ ] Help Centre entry point is visible and discoverable.
- [ ] Search works for titles, keywords and common user language.
- [ ] Articles are reviewed against current source and deployed UI.
- [ ] Contextual help opens the correct article/section.
- [ ] Tours work on desktop and mobile, are keyboard accessible and can always be dismissed.
- [ ] Every tour target is checked for presence and visibility.
- [ ] Spectral-IQ evidence is retained and inspected for the relevant verification run.
- [ ] No weather acquisition, processing, map, radar, forecast, alert or cron behaviour is changed by this feature.
