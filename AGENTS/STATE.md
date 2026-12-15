# State

Repo-local snapshot. Overwrite each iteration. Cross-repo view → `../AGENTS/STATE.md`.

## Goal

Browser playback pages for downloaded media on the media host: `/watch/<id>` +
`/series/<id>` with Telegram-friendly OG previews, range/X-Sendfile streaming, and
an HTTP register/sweep API driven by the bot — no transcode, no Telegram upload.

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
  written earlier. Pushed; not yet pulled on `homesrv`.

## Next

- `git pull --ff-only` on `homesrv`, then `sudo -u www-data php bin/backfill-hvc1.php`
  for the 15 HEVC share files tagged `hev1`.

## Open questions

- The `hvc1` fix is verified with ffprobe only. The owner still has to open
  `/watch/rt-6803897` on an iPhone or iPad.
- Original files that are served as they are (`not_needed`: mp4, mov) can carry
  `hev1` too. The app never modifies originals, so those would need a share copy.

## Deferred

- **Watch-page access tokens with TTL.** Watch URLs are guessable (public path =
  `media_id`). Add a `tokens` table + `POST /api/tokens` (Bearer-auth) returning
  `/watch/<id>?token=…`; `watch.php`/`stream.php` require the token when one exists
  for a record; lazy-purge expired rows. Back-compat: records without a token row
  keep working. Deferred — all users share one Telegram chat today.
