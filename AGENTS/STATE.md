# State

Repo-local snapshot. Overwrite each iteration. Cross-repo view → `../AGENTS/STATE.md`.

## Goal

Browser playback pages for downloaded media on the media host: `/watch/<id>` +
`/series/<id>` with Telegram-friendly OG previews, range/X-Sendfile streaming, and
an HTTP register/sweep API driven by the bot. Every record gets a version that plays
on any device: the original when it already does, otherwise a lite copy
(H.264 1080p, stereo AAC) next to it.

## Now

- Deployed at `/opt/media-watch-web` on the media host (`v.wildcar.ru`), wired to
  the bot's completion poller (register on download complete, prune on sweep).
- Movie/series/cartoon register, remux-to-mp4 (stereo AAC), X-Sendfile downloads,
  OG/Telegram previews, and the hourly `media-watch-sweep.timer` are all live.
- Harness migrated to the `agent-template` layout (PHP-flavoured).
- 2026-11-08: `DELETE /api/records/{id}?purge=1` (cascade to episodes + unlink
  share mp4s) for the bot's `/torrents` delete-with-files; live on `homesrv`.
- 2026-12-15: the remux worker tags copied HEVC as `hvc1` (black frame on iPhone and
  iPad with ffmpeg's default `hev1`); `bin/backfill-hvc1.php` re-tags share files
  written earlier. Live on `homesrv` since 2026-12-15; the backfill re-tagged all 15
  HEVC share files (96 GiB, 0 failed) and the owner confirmed on an iPhone that
  `/watch/rt-6803897` now shows the picture.

- 2026-12-16: **lite copies implemented; live on `homesrv` the same day** (see the
  next entry). Three paths at
  registration, the encode queue with `/api/lite/*`, local encoding
  (`bin/lite-local.php` + `deploy/media-watch-lite.{service,timer}`), the watch and
  series pages, `bin/backfill-lite.php`, and the worker (`worker/lite_worker.py`).
  Everything sits behind `lite_enabled`, off by default: with it off the site
  behaves as before. Checked on the dev host only: `php tests/api_smoke.php`
  (lite checks run real ffmpeg, including the HDR chain and the real worker) and
  the worker's unit tests.
- 2026-12-16, `homesrv`, seen from outside over the API (no shell access from dev):
  `lite_enabled` on, backfill done, 63 records — 11 `not_needed`, 22 fast copies
  (first one `ready` and served: `/watch/rt-5620949-s01e01`, 837 MB vs 1013 MB),
  28 encodes, 1 `failed`. Records still waiting keep playing from `Share`.
  Later the same evening: the `Clip` tree was opened to `www-data` and the failed
  record re-queued (0 failed), the "720p" label fix is live. Open points:
  (a) HDR colours are unchecked; (b) Plex merge is confirmed for a film only.
- 2026-12-16 19:17 UTC, first full encode through: `rt-4243977` («Фокус Покус»)
  encoded by `homepc` in about 45 min, 13.3 GB → 3.3 GB, 1916x1042, served by
  `/watch` and `?share=1`. The owner's Plex shows the film as one item with two
  versions (1080p 19.8 Mbps and 1080p 4.8 Mbps), so `Name.mkv` + `Name.lite.mp4`
  merge in the film library and no `.plexignore` is needed there. `homepc` now
  runs at 60–95 fps; 27 encodes and 5 fast copies left, 0 failed.

## Next

Rollout, in this order (commands in `deploy/README.md`, "Lite copies"):

1. ~~Plex merge check~~ — seen on the live library 2026-12-16: a film merges into
   one item with two versions. On home Wi-Fi with no quality limit Plex played the
   original, which says nothing about limited quality. Still to look at: an
   episode, and one play with the client limited to 8 Mbps 1080p (see Open
   questions).
2. ~~`git pull` on `homesrv`; install the lite timer~~ — done 2026-12-16, switch on.
3. ~~Worker on `homepc`~~ — installed by the `toolbox` session 2026-12-16, encoding.
4. Download one new film and follow it from registration to `.lite.mp4` and to the
   bot's second message (never seen live).
5. ~~Backfill~~ — run 2026-12-16: 23 fast copies, 29 encodes, 11 untouched. Let the
   queue drain (roughly a day on `homepc`), then check that `Share/` emptied.
6. When `Share/` is empty: remove `bin/remux-worker.php`, `bin/backfill-remux.php`,
   `bin/backfill-hvc1.php`, `MEDIA_WATCH_SHARE_DIR`, `share_path`.

## Open questions

- Some videos reportedly play without sound on iPhone or iPad. No example yet, cause
  unknown.
- Original files that are served as they are (`not_needed`: mp4, mov) can carry
  `hev1` too. The app never modifies originals, so those would need a share copy.
  On 2026-12-15 all 12 such records on `homesrv` were H.264, so none is affected.
- Plex merges a film's `Name.mkv` and `Name.lite.mp4` into one item with two
  versions (seen 2026-12-16). Which one it plays under a quality limit is open:
  Plex's docs only say "the most suitable version"; forum reports are mixed (picks
  a version that direct-plays under the limit vs. takes the biggest file and
  transcodes it). The one observation so far — original on unlimited home Wi-Fi —
  fits both. Test: client quality 8 Mbps 1080p, play without choosing a version,
  read Direct Play / Transcode and the bitrate in the Plex dashboard. A limit
  under the copy's ~5 Mbps (e.g. 4 Mbps 720p) cannot direct-play the lite copy
  either. Not looked at: episodes, and whether `.plexignore`
  with `*.lite.mp4` works on this Plex version (matters for `Clip` only).
- `www-data` could not write into `Clip/<folder>` created by `movie` (2775, group
  `movie`); the owner opened the `Clip` tree on 2026-12-16. Whether new folders
  inherit that depends on how it was done (default ACL vs one-off).
- Tone-mapped colours have not been looked at by a person.
- The duration check (within 2 s of the source) compares container durations. A
  source with an audio track longer than its video could be refused; none seen.

## Deferred

- **Watch-page access tokens with TTL.** Watch URLs are guessable (public path =
  `media_id`). Add a `tokens` table + `POST /api/tokens` (Bearer-auth) returning
  `/watch/<id>?token=…`; `watch.php`/`stream.php` require the token when one exists
  for a record; lazy-purge expired rows. Back-compat: records without a token row
  keep working. Deferred — all users share one Telegram chat today.
