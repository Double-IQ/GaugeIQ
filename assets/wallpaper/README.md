# Animated iPhone Wallpaper Concept

A cinematic, fictional network-routing / hacker-interface wallpaper concept. This is **not GaugeIQ** and it does not connect to real servers.

## Artwork
- `gaugeiq-lockscreen.svg`: matching portrait still composition with the upper area kept clear for the iOS clock.
- `gaugeiq-home.svg`: matching Home Screen still composition.
- `network-wallpaper-preview.html`: browser preview with animated route pulses, node activity, and rotating connection logs.

## iPhone format and behaviour
The SVGs are still-image source artwork. The HTML file is an animated preview, not an iPhone wallpaper format. iOS does not run HTML, CSS, JavaScript, or SVG animation as a wallpaper.

A native iPhone Live Photo consists of a still image paired with a short movie resource. The movie and still must carry matching Live Photo identity metadata, including the movie content identifier and the still-image maker-note identifier. A normal MP4 plus a JPG is not automatically a Live Photo.

On supported iOS versions, a Live Photo can be selected for the Lock Screen. Its motion is a short wake/activation effect, **not a continuously running video wallpaper**. The Home Screen uses a still image. See Apple's guides:
- https://support.apple.com/en-ae/120734
- https://developer.apple.com/documentation/avfoundation/avcapturephotosettings/livephotomoviemetadata
- https://developer.apple.com/documentation/avfoundation/capturing-and-saving-live-photos

## Current status
- [x] Static Lock Screen and Home Screen SVG concepts.
- [x] Animated browser preview.
- [x] First 4-second, 24 fps portrait MP4 prototype rendered separately for visual review.
- [ ] Refined final motion render and matching still.
- [ ] Genuine Live Photo metadata pairing and Photos-library import.
- [ ] Test on the target iPhone before calling it install-ready.

The separate MP4 prototype is not yet included in this repository draft and is not yet a verified Live Photo.

All locations, routes, encryption labels, and connection states are fictional visual effects. Nothing here indicates real traffic, a VPN, or an active encrypted connection.
