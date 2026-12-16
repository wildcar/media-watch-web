# media-watch-web — functional & technical specification

Source of truth for *what this repo does* and *how it is built*. Cross-repo contract
(the download pipeline that feeds this app, the `media_id` scheme, hosts) lives in
`../AGENTS/SPEC.md`; this document is the repo-local detail.

## Purpose

Browser playback pages for video files already downloaded to the media host. For a
registered record the app:

- renders `/watch/<id>` — an HTML5 player page with Open Graph / Twitter Card meta
  so Telegram builds a rich preview (and, when dimensions are known, an inline
  player);
- renders `/series/<id>` — a season/episode index for series records;
- streams files over HTTP Range (or via `mod_xsendfile`) — **no Telegram upload,
  no mutation of the original file**;
- with `lite_enabled` on, makes a **lite copy** of every file that does not already
  play everywhere: one H.264 1080p / stereo AAC MP4 next to the original
  (`<name>.lite.mp4`). Light sources get a stream copy in minutes; heavy ones are
  fully encoded by a worker PC, or by this host when the worker is away
  (see "Lite copies");
- with `lite_enabled` off (the default), works as before: remuxes non-browser
  containers (mkv, etc.) to `Share/<id>.mp4` in the background, no transcode;
- exposes an HTTP API (`POST /api/register`, `GET /api/records`,
  `DELETE /api/records/{id}`, `/api/lite/*`) for the bot orchestrator and the
  encode worker, plus CLI scripts.

## Stack

- PHP 8.3, `declare(strict_types=1)`, no Composer dependencies (plain PHP).
- Apache + `mod_php`/PHP-FPM, `mod_rewrite` for pretty URLs, optional
  `mod_xsendfile` for real `Content-Length` on downloads.
- SQLite via PDO (WAL, `synchronous=NORMAL`); single `records` table.
- External binaries: `ffprobe` (probe dimensions/codecs at register), `ffmpeg`
  (remux worker).
- Config from env vars, overridable by `config.local.php`.

## URL surface

`public/.htaccess` rewrites (Apache; the built-in PHP dev server ignores it — use
the `*.php?id=` forms locally). The `.htaccess` also re-exports `Authorization`
into `HTTP_AUTHORIZATION` so the Bearer token survives to PHP.

| Route | Script | Purpose |
|-------|--------|---------|
| `GET /watch/<id>` | `watch.php` | Player page + OG/Twitter meta |
| `GET /series/<id>` | `series.php` | Episode index for a series parent id |
| `GET /stream/<id>` | `stream.php` | Range stream of the original file; `?share=1` serves the browser-playable copy (lite copy, else the share mp4, else an original that plays as it is); `?download=1` sends `Content-Disposition: attachment` |
| `* /api/...` | `api.php` → `MediaWatchApi` | JSON API (below) |
| `GET /` | `index.php` | Static "service is running" page |

### HTTP API (`MediaWatchApi`)

Bearer auth via `api_token` / `MEDIA_WATCH_API_TOKEN`. Empty token ⇒ every endpoint
returns `503 api_disabled` (refuses to run as an open relay). `hash_equals` compare.

- **`POST /api/register`** — body `{path, title, media_id, kind?, description?,
  poster_url?, mime_type?}`.
  - `media_id` required, validated against `MEDIA_ID_REGEX` (see below).
  - `path` = file → registers that file; `path` = directory:
    - `kind` in {`movie`,`cartoon`} → largest video file wins (skips `*sample*`);
    - `kind=series` → recursive scan, one record per episode; unparsable files →
      `warnings[]`.
  - Episode id suffix `<media_id>-sNNeNN`; collision with a *different* file appends
    `-2`,`-3`,…; same-path re-register is idempotent (upsert).
  - Files named `*.lite.mp4` are this app's own copies: skipped in a directory
    scan, refused when given directly.
  - Each record carries `lite_status` (`""` while lite copies are off,
    `not_needed`, `pending`, `running`, `ready`, `failed`) and `lite_mode` (`""`,
    `remux`, `encode`). `pending`/`running` means the link exists but the video
    is still being prepared.
  - 200 `{records:[…watch_url,stream_url,lite_status,lite_mode…], warnings:[]}`; errors
    `400 invalid_json|invalid_argument|no_records`, `401 unauthorized`,
    `503 api_disabled`.
- **`GET /api/records`** — `{ids:[…]}`, lightweight id list; the bot diffs it against
  its own `watch_records` to prune entries the sweep removed.
- **`DELETE /api/records/{id}`** — `{id, deleted: bool}`; row only.
  `?purge=1` → also every child id (`<id>-…`: series episodes, `-2` collision
  suffixes; matched by `substr`, not `LIKE`) and each removed row's `share_path`
  mp4 and lite copy (plus the folders the lite copies leave empty, never a media
  root); returns `{id, deleted, deleted_ids[], shares_removed, lites_removed}`.
  404 when nothing matched. The bot sends it when a download is deleted together
  with its files.
- **`/api/lite/*`** — the lite-copy queue, see "Lite copies".

### `media_id` register regex

```
^(imdb-tt\d{7,10}|rt-\d+|yt-[A-Za-z0-9_-]{6,32}|dl-[a-f0-9]{12})$
```

`rt-` rutracker topic id (default), `yt-` YouTube video id, `dl-` sha1(url)[:12] for
other yt-dlp sources, `imdb-tt…` reserved. The bot owns the id — the app never
derives one (server-side `slugify`/`makeBaseId` were dropped on the move to
composite ids).

### Episode parsing (series)

Tried in order against the filename: `SxxEyy` → `1x02` → `Season N … Episode M`.
Fallback for rutracker layouts that bury the season in a directory name
(«Сезон 9», «Season 9», «S09») and number files raw (`01. ….mkv`):
`parseEpisodeFromPath` pulls a leading number as the episode and walks the directory
chain (deepest first, then the registration root's own basename) for the season.
Double-episode `23-24.…` collapses to the first number.

## `records` table

Single table, `id TEXT PRIMARY KEY`. Columns:

| Column | Notes |
|--------|-------|
| `id` | composite `media_id`; series episodes get `-sNNeNN` |
| `file_path` | resolved absolute path (validated against `media_roots`) |
| `title`, `description`, `poster_url` | metadata (UTF-8) |
| `mime_type` | finfo-detected if not supplied |
| `kind` | `movie` \| `series` \| `cartoon` (anything else coerced to `movie`) |
| `video_width`, `video_height` | from ffprobe; 0 if probe failed |
| `duration_seconds` | from ffprobe `format=duration` |
| `share_path` | path of the remuxed mp4 (`Share/<id>.mp4`) when applicable |
| `remux_status` | `not_needed` \| `pending` \| `running` \| `ready` \| `failed` |
| `remux_error` | last remux failure message |
| `lite_status` | `""` (never evaluated) \| `not_needed` \| `pending` \| `running` \| `ready` \| `failed` |
| `lite_mode` | `remux` (fast copy) \| `encode`; `""` when no copy is made |
| `lite_path` | `<original without extension>.lite.mp4` while `pending`…`ready` |
| `lite_error` | reason of a failure; known causes start with a code (`dv5:`, `no_video:`, `not_writable:`) |
| `lite_priority`, `lite_queued_at`, `lite_attempts` | queue order (0 = new download, 1 = backfill; then time, then id) and failed attempts |
| `lite_job_id`, `lite_worker`, `lite_lease_until`, `lite_started_at`, `lite_percent`, `lite_fps` | the current hand-out of a `running` job |
| `source_size`, `source_mtime` | the original as it was when evaluated; a change means "the release was updated" |
| `created_at`, `updated_at` | ISO-8601 UTC |

A second table `lite_state(key, value)` holds `worker_name` / `worker_seen` (unix
time of the remote worker's last call).

Schema is created `IF NOT EXISTS`; later columns are added by idempotent
`PRAGMA table_info` + `ALTER TABLE ADD COLUMN` migrations (SQLite lacks
`ADD COLUMN IF NOT EXISTS`).

## Remux-to-mp4 worker

On register, `decideRemux` classifies the file:

- browser-playable extension (`mp4/m4v/webm/ogv/mov`) → `not_needed`.
- video codec H.264/HEVC in a non-browser container → `pending`; the share path is
  `Share/<id>.mp4`. If that file already exists and is non-empty → `ready` (reuse,
  don't re-spawn — re-muxing a big release wastes an hour).
- no video stream / non-remuxable codec / unset share dir → `failed`.

`pending` ⇒ `spawnRemuxWorker` detaches `bin/remux-worker.php <id>` via
`nohup … &` so the HTTP request returns immediately. The worker:

- carries video with `-c:v copy` (H.264/HEVC ride along);
- **tags copied HEVC as `hvc1`** (`-tag:v hvc1`): ffmpeg's default for a copied
  HEVC stream is `hev1`, and Apple players (Safari, iOS, iPadOS) show a black frame
  with working sound for it. H.264 keeps ffmpeg's default `avc1`. The rule lives in
  `MediaWatchStorage::shareVideoTag`;
- **forces stereo AAC audio** (`-c:a aac -b:a 192k -ac 2`) **unconditionally** —
  browsers render 5.1 AAC silent; `audioStrategy` exists but stereo-AAC always wins
  in practice;
- writes to `Share/<id>.mp4` (per-record, `www-data:www-data`), holds an advisory
  `flock` so a duplicate spawn no-ops;
- updates the row `running` → `ready`/`failed`.

This is the behaviour with `lite_enabled` off. With it on, nothing new goes to
`Share/`; existing share files keep serving until a lite copy replaces them.

## Lite copies

Switch: `lite_enabled` (default off). Rules live in `MediaWatchLiteProfile`
(`src/LiteProfile.php`), the queue in `MediaWatchLiteQueue` (`src/LiteQueue.php`).
Decision record: `docs/adr/0001-lite-copies.md`.

### Format

MP4, H.264 High 8-bit `yuv420p`, at most 1920x1080 (portrait: 1080x1920), never
enlarged, one stereo AAC 192k track, `-movflags +faststart`:

```
-c:v libx264 -preset medium -crf 22 -maxrate 5000k -bufsize 10000k -profile:v high -level 4.1 -pix_fmt yuv420p
-c:a aac -b:a 192k -ac 2
```

- Audio track: the first tagged `rus`; else the default one; else the first.
- Filters, in this order: `yadif` for interlaced video; `scale` when the source
  is larger than the box or has an odd side; for HDR (`color_transfer`
  `smpte2084` / `arib-std-b67`) the chain
  `zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p`.
- Level 4.2 instead of 4.1 for sources faster than 30 frames a second above 720p.
- Subtitles, data streams, chapters and source tags are dropped.
- Height, `crf`, `maxrate`, preset are settings (`lite_height`, `lite_crf`,
  `lite_maxrate_kbps`, `lite_preset`).

### Three paths at registration

One rule for every record, yt-dlp downloads included. "Light video" = H.264,
8-bit, progressive, inside the box, video bitrate known and ≤ `lite_light_kbps`
(6000). When a stream has no bitrate of its own (Matroska), it is the overall
bitrate minus the audio tracks whose bitrate is known.

| Path | When | What happens |
|---|---|---|
| `not_needed` | light video, MP4-family container, the wanted audio track is the first one and is AAC with ≤2 channels | the page plays the original |
| `pending` / `remux` | light video, container or audio in the way | this host stream-copies the video and re-encodes the audio (`bin/lite-remux.php`, started detached; one runner at a time takes the fast copies in turn) |
| `pending` / `encode` | everything else | the job waits in the queue |
| `failed` | no video stream; Dolby Vision profile 5 (no HDR10 base layer, colours come out wrong); the original's folder is not writable | nothing is made, the page explains |

`lite_encode_all` turns fast copies into encodes. A fast copy whose ffmpeg run or
check fails is queued as an encode.

Registering the **same unchanged file** again keeps its state. When the size or
modification time changed, the old copy (and a share file) is deleted and the
record is evaluated afresh. A valid `<name>.lite.mp4` found next to a freshly
evaluated file (moved folder, wiped registry) is adopted as `ready`.

### Queue

- Order: `lite_priority` (0 new downloads, 1 backfill), then `lite_queued_at`
  (one timestamp per register call), then id — episodes of one download in order.
- **One encode at a time** for the whole system (one old disk). Fast copies are
  not counted.
- A hand-out gets a fresh random `lite_job_id`; the unfinished file is
  `<lite_tmp_dir>/<job_id>.mp4` (default `<media_base>/Video/.lite-tmp/`, same
  filesystem, outside every Plex library). The site moves it into place by rename
  and sets mode 0664.
- **Lease** `lite_lease_seconds` (300). A holder that stops extending it loses the
  job: back to `pending`, temporary file deleted. Lease expiry does not count as a
  failed attempt.
- No job is handed out while the media disk has less than `lite_min_free_gb` (50).
- Every finished file is checked with ffprobe before it is accepted: MP4, H.264,
  `yuv420p`, exactly one stereo AAC track (when the source has audio), duration
  within 2 s of the source. A refused encode → `failed`.
- `fail` returns the job to the queue; the third failure (`lite_max_attempts`)
  leaves it `failed`.

### Worker API

`worker_token` / `MEDIA_WATCH_WORKER_TOKEN`, separate from the bot's token; empty
⇒ the four worker calls answer `503 lite_api_disabled`.

- **`POST /api/lite/claim`** `{worker, encoders}` → `204` when there is nothing to
  give, else `{job_id, record_id, source, output, argv, duration_seconds,
  lease_seconds}`. `source` / `output` are relative to `media_base` with forward
  slashes (`Video/Movie/x.mkv`, `Video/.lite-tmp/<job_id>.mp4`); the worker joins
  them onto its own mount. `argv` is the complete ffmpeg argument list with the
  placeholders `{in}` and `{out}`; it ends with `-progress pipe:1 -nostats -f mp4
  {out}`. Only the site builds the command.
- **`POST /api/lite/jobs/<job_id>/heartbeat`** `{percent, fps}` every 30 s → `200`,
  or `409 job_lost`: stop ffmpeg.
- **`POST /api/lite/jobs/<job_id>/complete`** → `200 {status:"ready"}`,
  `422 verification_failed`, or `409`.
- **`POST /api/lite/jobs/<job_id>/fail`** `{error}` → `200` or `409`.
- **`GET /api/lite/status[?ids=a,b]`** — bot token or worker token.
  `{enabled, queue_length, current:{id,title,percent,fps,worker,eta_seconds}|null,
  worker:{name,last_seen,seconds_ago}|null, records:{<id>:{status,mode,percent,
  error,reason}}}`. `queue_length` counts waiting encodes without the current one.
  `records` holds only the asked ids that exist; `reason` is a sentence for people
  (Russian) for a failed record.

The worker itself is `worker/lite_worker.py` (Python 3.11+, standard library
only); see `worker/README.md`.

### This host encodes by itself

`bin/lite-local.php`, every minute from `media-watch-lite.timer`:

1. returns expired jobs to the queue, removes stale files from the temporary
   folder, restarts the fast-copy runner if fast copies are waiting;
2. if `lite_local_enabled`, no worker call for `lite_local_idle_seconds` (180) and
   no encode running: takes one job as worker `local` and runs the same `argv`
   through `nice -n 19 ionice -c 3`, same check on the result.

When the remote worker claims while this host is encoding and the job is under
50 %, the worker gets that job under a new job id; the local run sees its
heartbeat fail, stops ffmpeg and deletes its file. At 50 % or more the worker
gets `204` until the local run ends.

### Pages

`MediaWatchStorage::playback()` picks the source for the player, `og:video` and
`stream.php?share=1`:

1. the lite copy, if `ready` and on disk;
2. the share file made by the old remux worker;
3. the original, if `not_needed` — or if the record played its original under the
   old extension rule (so no link breaks while records move to lite copies);
4. otherwise a state: `pending` (queued: how many encodes are ahead; running:
   percent, progress bar, time left; meta-refresh every 30 s), `failed` (the
   reason, download link), `unplayable`.

The watch page offers two downloads when a lite copy exists (lite and original,
each with its size). `og:video:width/height` are those of the copy. The series
page marks episodes that do not play yet.

### Moving off Share/

`bin/backfill-lite.php [--dry-run] [--retry-failed]` evaluates records that were
never evaluated: fast copies start at once, encodes join the queue at priority 1.
When a record's lite copy becomes `ready`, its share file is deleted and
`share_path` cleared. Once `Share/` is empty the remux code goes
(`bin/remux-worker.php`, `bin/backfill-remux.php`, `bin/backfill-hvc1.php`,
`MEDIA_WATCH_SHARE_DIR`, `share_path`).

### Plex

Lite copies sit in the library folders. Whether Plex merges
`Name.mkv` + `Name.lite.mp4` into one item with two versions has not been checked.
If it does not, hide the copies with a `.plexignore` holding `*.lite.mp4` in the
library root. `Video/Clip` (no title matching) needs that file in any case.

## Open Graph / Telegram preview rules

- Emit `og:title`, `og:description`, `og:type=video.movie`, `og:url`, `og:image`
  (poster), and — when something is playable — `og:video*` + `twitter:player*`
  pointing at the playable source (original or share mp4).
- **`og:video:width`/`og:video:height` are required** — without them Telegram
  refuses the inline player and falls back to a plain link card. Emitted only when
  ffprobe populated the dimensions.
- **`robots: noindex`** only — `nofollow` kills the preview entirely.
- Telegram inline video size limit ~20 MB; bigger files show only the og:image
  card (by design). `@WebpageBot` flushes the preview cache when og tags change.

## Streaming

`MediaWatchStreamer` serves the file with `Accept-Ranges: bytes`, `Content-Range`,
`206 Partial Content`, MIME detection, no transcode. `?download=1` ⇒
`Content-Disposition: attachment`. With `use_xsendfile` on, PHP only sets headers
and emits `X-Sendfile: <path>`; Apache `sendfile(2)`s the body and emits a **real
`Content-Length`** — PHP-FPM streaming otherwise forces `Transfer-Encoding: chunked`
and the browser shows no download ETA. Requires `mod_xsendfile` + `XSendFilePath`
whitelisting `/mnt/storage/Media` (see `AGENTS/ENV.md`).

## `bin/sweep-missing.php` (hourly cleanup)

`sweepMissing()` drops every row whose `file_path` no longer exists on disk and
unlinks the matching `Share/<id>.mp4` and lite copy, returning deleted ids. Then
`sweepOrphans()` deals with `*.lite.mp4` files under the media roots that no record
points at: one whose original is gone too is deleted (unless it was written within
the last hour), one that still sits next to its original is only listed. Files get deleted
routinely (rutracker re-uploads supersede; manual Plex clears; storage cap), so
without this `/watch/<id>` 404s and the bot's `/list` shows dead links. Run via the
`media-watch-sweep.timer` systemd unit hourly (`--quiet` for the timer).

## CLI scripts (`bin/`)

`register.php` / `delete.php` (manual single-record CRUD), `remux-worker.php` (spawned
worker), `sweep-missing.php` (cleanup), `lite-remux.php` (fast-copy runner),
`lite-local.php` (minute tick: housekeeping + local encode), `backfill-lite.php`
(bring old records into the lite queue), `backfill-dimensions.php` (re-probe rows with
`width=0`), `backfill-remux.php` (re-evaluate remux for pre-feature rows),
`backfill-hvc1.php` (re-tag `ready` HEVC share files that still carry `hev1`: stream
copy into `<share>.retag.tmp`, tag and size checked, then renamed over the share file;
`--dry-run` lists them),
`wipe-records.php` (one-shot post-migration table clear).

## Configuration

Env first, then `config.local.php` overrides. Keys: `MEDIA_WATCH_BASE_URL`,
`MEDIA_WATCH_DB_PATH`, `MEDIA_WATCH_MEDIA_ROOTS` (comma-separated allowlist —
register refuses files outside it), `MEDIA_WATCH_SITE_NAME`, `MEDIA_WATCH_API_TOKEN`,
`MEDIA_WATCH_SHARE_DIR` (default `/mnt/storage/Media/Video/Share`),
`MEDIA_WATCH_USE_XSENDFILE`, `MEDIA_WATCH_PHP_CLI` (worker spawn), and the
`lite_*` / `worker_token` / `media_base` group for lite copies. Detail in
`AGENTS/ENV.md`.

## Current state

- Deployed on the media host, wired to the bot's completion poller end to end.
- Movie / series / cartoon registration, remux-to-mp4, X-Sendfile downloads,
  OG/Telegram previews, hourly sweep — all live.
- Lite copies: implemented, off by default, not deployed (see `AGENTS/STATE.md`).
- Watch URLs are public (path = `media_id`, guessable). Token-gated access is
  deferred — see `AGENTS/STATE.md`.
