# ADR-0001: Lite copies replace the remux into Share/

**Status:** Accepted
**Date:** 2026-12-16
**Deciders:** owner (profile, fast copy and placement approved 2026-12-16); task brief from the `toolbox` session
**Scope:** `src/Lite*.php`, `src/Storage.php`, `src/Api.php`, `public/{watch,series,stream}.php`, `bin/lite-*.php`, `bin/backfill-lite.php`, `worker/`, `records` schema

---

## Context

Until now the app never transcoded video. A file a browser cannot open was
remuxed into `Share/<id>.mp4`: video stream copied, audio re-encoded to stereo
AAC. That left three problems:

- The copy was as heavy as the original (4K HEVC up to 19 GB) and did not open
  on every device: black frame on iPhone and iPad, sometimes no sound.
- The rule "this extension plays as it is" let through `mp4` files with HEVC or
  5.1 audio that did not play.
- A source in a codec that cannot be copied into MP4 (`mpeg4` in `.avi`) had no
  playable version at all.

`Share/` held 199 GB for 51 records.

## Decision

The app makes a **lite copy**: one MP4 that plays everywhere, written next to
the original as `<name>.lite.mp4`. H.264 High 8-bit, at most 1080p, one stereo
AAC 192k track, `+faststart`; `libx264 -preset medium -crf 22 -maxrate 5M`.
HDR is tone-mapped, interlaced video deinterlaced.

At registration the file is probed and takes one of three paths:

| Path | When | Cost |
|---|---|---|
| `not_needed` | MP4-family container, H.264 8-bit ≤1080p ≤6 Mbit/s progressive, first audio track is the wanted one and is AAC ≤2 channels | none |
| fast copy (`remux`) | the video qualifies, the container or audio does not | minutes, on the media host |
| `encode` | everything else | 40-60 min on the worker, 4-6 h on the media host |

Encodes go to a queue inside the app. A worker on a fast PC pulls jobs over
HTTP (`/api/lite/*`, its own token); the media host encodes by itself when the
worker has been silent for 3 minutes. One encode runs at a time. A job is held
by a 5-minute lease.

Originals are still never modified. The stereo-AAC rule stays.

## Consequences

- `/watch/<id>` for a heavy source starts playing after the encode, not after
  minutes. The bot says so and sends a second message when the copy is ready.
- The watch page shows 1080p SDR. The 4K HDR original stays in Plex and behind
  "download original".
- The copy sits in the Plex library folder. Whether Plex merges it with the
  original as a second version was not known when this was written; if it does
  not, `*.lite.mp4` is hidden from Plex with `.plexignore`.
- Catalogue registration, purge and sweep must all know about `*.lite.mp4`.
- The media host can be busy on all four threads for hours when the worker is
  away. Both the delay and the mode are settings.
- `Share/` and the remux code stay until every record has a lite copy
  (`bin/backfill-lite.php`), then go.

## Alternatives considered

- **Keep remuxing, fix cases one by one** (the `hvc1` tag was such a fix) — the
  copy stays heavy and every new device quirk needs another fix.
- **720p profile** — rejected by the owner.
- **Encode light sources too** — worse picture, hardly smaller file, hours
  instead of minutes. Kept as the `lite_encode_all` setting, off by default.
- **The site calls the worker** — needs an open port and a firewall rule on the
  PC; pulling works the same from Windows and Linux and shows the site when the
  worker was last alive.
- **GPU encoder (`h264_amf`)** — twice as fast at the same measured quality,
  but not available on the media host; one encoder keeps one command
  everywhere. The `encoders` field of the claim call is reserved for it.
- **Copies in a separate folder** — Plex would not see them next to the
  original, and deleting a release would leave them behind.
