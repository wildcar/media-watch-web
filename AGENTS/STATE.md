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
  (a) `homepc` called the API once (18:25:33 UTC, `--once`-like), the server's
  running encode restarted from zero right after, then the worker went silent —
  not yet a working install, `homesrv` still encodes alone at ~7 fps (~5 h per
  film, 29 in the queue); (b) no full encode has finished on `homesrv` yet;
  (c) HDR colours and the Plex merge are unchecked.

## Next

Rollout, in this order (commands in `deploy/README.md`, "Lite copies"):

1. By hand, before switching anything on: encode one film and one episode with the
   profile, put the copies next to the originals, refresh Plex. Note whether Plex
   merges the two files into one item and which version it picks when quality is
   limited. Not merged → `.plexignore` with `*.lite.mp4` in the library roots.
2. ~~`git pull` on `homesrv`; install the lite timer~~ — done 2026-12-16, switch on.
3. Install the worker on `homepc` (done by the `toolbox` session; it needs
   `worker/lite_worker.py`, `worker/README.md` and the worker token).
4. Set `worker_token`, `media_base`, `lite_enabled`; download one new film and
   follow it from registration to `.lite.mp4`.
5. `bin/backfill-lite.php --dry-run`, then for real. Expected on 2026-12-16 data:
   23 fast copies, 28 encodes (about 12 h on the worker), 12 `Clip` records
   untouched.
6. When `Share/` is empty: remove `bin/remux-worker.php`, `bin/backfill-remux.php`,
   `bin/backfill-hvc1.php`, `MEDIA_WATCH_SHARE_DIR`, `share_path`.

## Open questions

- Some videos reportedly play without sound on iPhone or iPad. No example yet, cause
  unknown.
- Original files that are served as they are (`not_needed`: mp4, mov) can carry
  `hev1` too. The app never modifies originals, so those would need a share copy.
  On 2026-12-15 all 12 such records on `homesrv` were H.264, so none is affected.
- Does Plex merge `Name.mkv` and `Name.lite.mp4` into one item with two versions,
  and does `.plexignore` with `*.lite.mp4` work on this Plex version? (Rollout
  step 1.)
- Can `www-data` write into every media folder on `homesrv`? A record whose folder
  is not writable fails at registration with `not_writable:`. `Clip/` is 2775 group
  `movie`; whether `www-data` is in that group was not checked (all 12 `Clip`
  records need no copy today).
- Tone-mapped colours have not been looked at by a person.
- The duration check (within 2 s of the source) compares container durations. A
  source with an audio track longer than its video could be refused; none seen.

## Deferred

- **Watch-page access tokens with TTL.** Watch URLs are guessable (public path =
  `media_id`). Add a `tokens` table + `POST /api/tokens` (Bearer-auth) returning
  `/watch/<id>?token=…`; `watch.php`/`stream.php` require the token when one exists
  for a record; lazy-purge expired rows. Back-compat: records without a token row
  keep working. Deferred — all users share one Telegram chat today.
