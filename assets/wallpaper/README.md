# Animated iPhone Wallpaper Concept

A cinematic, fictional network-routing / hacker-interface wallpaper concept. This is **not GaugeIQ** and it does not connect to real servers.

## Artwork
- `gaugeiq-lockscreen.svg`: matching portrait still composition with the upper area kept clear for the iOS clock.
- `gaugeiq-home.svg`: matching Home Screen still composition.
- `network-wallpaper-preview.html`: browser preview with animated route pulses, node activity, and rotating connection logs.

## iPhone format and behaviour
iOS does not run HTML, CSS, JavaScript, or SVG animation as a wallpaper. A normal MP4 plus a JPG is not automatically a Live Photo.

A Live Photo is a paired still image and QuickTime movie. At minimum, the pair needs:
- the same UUID in the still image's Apple MakerNote AssetIdentifier and the movie's `com.apple.quicktime.content.identifier` metadata;
- a timed `com.apple.quicktime.still-image-time` metadata track marking the matching still frame;
- a valid QuickTime MOV container and intact metadata after packaging.

For Lock Screen wallpaper use, additional Live Photo movie metadata/tracks may be needed beyond the basic still/movie pairing. The implementation being evaluated for this project adds the Live Photo info track and still-image-time tracks, uses a 60 fps motion stream, and checks the output structure. This is why the first MP4 prototype (720 × 1560, 24 fps, 4 seconds) is a visual preview only and is **not** the final wallpaper master.

Apple's documentation:
- https://developer.apple.com/documentation/avfoundation/avcapturephotosettings/livephotomoviemetadata
- https://developer.apple.com/documentation/avfoundation/capturing-and-saving-live-photos
- https://support.apple.com/en-ae/120734

Technical format references used for investigation:
- https://github.com/ChasonJiang/Video2LivePhoto
- https://videotolive.app/specs/apple-live-photo-format/

## Installation expectations
The intended delivery is an Apple Live Photo package (a `.pvt` folder, normally transferred as a `.pvt.zip`) containing the paired still, MOV, and `metadata.plist`. The UUIDs must match and the MOV must retain its metadata tracks. A ZIP containing an ordinary JPG and MP4 is not sufficient.

On supported iOS versions, a Live Photo can be selected for the Lock Screen. Its motion is a short wake/activation effect, **not** a continuously running video wallpaper. The Home Screen uses a still image. A successful metadata check is necessary but not proof of successful import or wallpaper playback; that final acceptance test must happen in Photos and on the target iPhone.

## Current status
- [x] Static Lock Screen and Home Screen SVG concepts.
- [x] Animated browser preview.
- [x] First 4-second, 24 fps portrait MP4 prototype rendered for visual review.
- [ ] Final wallpaper motion master rendered to the appropriate iPhone Live Photo profile.
- [ ] Matching still with Apple MakerNote AssetIdentifier.
- [ ] MOV with matching content identifier, still-image-time, and wallpaper-specific metadata tracks.
- [ ] Package as `.pvt.zip` and run structural verification.
- [ ] Import into Photos and test Lock Screen playback on the target iPhone.

The separate MP4 prototype is not yet included in this repository draft and is not a verified Live Photo.

All locations, routes, encryption labels, and connection states are fictional visual effects. Nothing here indicates real traffic, a VPN, or an active encrypted connection.
