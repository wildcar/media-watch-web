# media-watch-web

Small Apache + PHP application that exposes browser playback links for local
video files already stored on the media host.

The app does **not** upload video into Telegram and never modifies an original.
Watch pages carry Open Graph metadata so Telegram builds a rich preview for the
link.

What the page plays depends on one switch, `lite_enabled`:

- **On — lite copies.** Every file gets a version that plays on any device. A
  file that already does (H.264 up to 1080p and 6 Mbit/s with stereo AAC in an
  mp4) plays as it is. Otherwise the app writes `<name>.lite.mp4` next to the
  original: H.264 1080p, about 4 Mbit/s, stereo AAC. Light sources get a stream
  copy in minutes on the media host. Heavy ones (4K, HEVC, HDR, `.avi`) are fully
  encoded by a worker on a fast PC (`worker/`), 40 to 60 minutes per film, or by
  the media host itself when the PC is off, 4 to 6 hours.
- **Off (default) — remux.** Files a browser can't play get a one-time
  background remux into `Share/<id>.mp4`: video copied, audio re-encoded to
  stereo AAC, no transcode. Incompatible video codecs are refused.

Default public base URL: `https://v.sitename.org`

## Features

- `GET /watch/<id>` — HTML page with Open Graph / Twitter Card metadata
  (`og:title`, `og:description`, `og:image`, `og:type=video.movie`, `og:url`,
  `twitter:card`) and an HTML5 `<video>` player. Browser-playable files play
  directly; the others show a "preparing" state (with lite copies: position in
  the queue, then percent and time left) until their copy is ready. With a lite
  copy the page offers two downloads, the lite version and the original.
- `GET /series/<id>` — index page for a multi-episode series: episodes grouped
  by season, each linking to its own `/watch/<id>` page.
- `GET /stream/<id>` — file streaming with MIME detection, `Accept-Ranges`,
  `Content-Range`, `206 Partial Content` (serves the original file;
  `?share=1` serves the browser-playable copy).
- HTTP registration API (Bearer-auth): `POST /api/register`,
  `GET /api/records`, `DELETE /api/records/{id}`. Consumed by the Telegram bot
  on download completion. A `register.php` / `delete.php` CLI does the same
  from the shell.
- Lite-copy queue API under `/api/lite/` for the encode worker (its own token)
  and `GET /api/lite/status` for the bot.
- SQLite registry for title metadata, file paths, and remux state. Hourly
  `bin/sweep-missing.php` drops records whose file vanished from disk (and the
  matching remuxed mp4).

## Repository Layout

```text
media-watch-web/
├── README.md
├── AGENTS.md
├── CLAUDE.md
├── AGENTS/
├── config.local.php.example
├── bin/
│   ├── register.php            # CLI register (single file or directory)
│   ├── delete.php              # CLI delete by id
│   ├── remux-worker.php        # background mkv → mp4 remux (lite copies off)
│   ├── lite-remux.php          # lite copies: fast copies, one at a time
│   ├── lite-local.php          # lite copies: minute tick, encodes when the worker is away
│   ├── backfill-lite.php       # one-off: bring old records into the lite queue
│   ├── sweep-missing.php       # hourly: drop records whose file is gone
│   ├── backfill-dimensions.php # one-off: fill video_width/height
│   ├── backfill-remux.php      # one-off: queue remux for old records
│   ├── backfill-hvc1.php       # one-off: re-tag HEVC share files hev1 → hvc1
│   └── wipe-records.php        # maintenance: clear the registry
├── deploy/
│   ├── apache-vhost.conf
│   ├── media-watch-sweep.{service,timer}
│   ├── media-watch-lite.{service,timer}
│   └── README.md
├── worker/
│   ├── lite_worker.py          # encode worker for a fast PC (Python 3.11+)
│   ├── lite-worker.example.toml
│   └── README.md
├── public/
│   ├── .htaccess               # rewrites /watch /stream /series /api
│   ├── index.php
│   ├── watch.php
│   ├── series.php
│   ├── stream.php
│   └── api.php
├── src/
│   ├── Storage.php             # SQLite registry + remux decision + source choice
│   ├── LiteProfile.php         # lite copies: rules and ffmpeg arguments
│   ├── LiteQueue.php           # lite copies: queue, leases, files
│   ├── LiteRunner.php          # lite copies: runs ffmpeg on this host
│   ├── Streamer.php            # range streaming
│   ├── Api.php                 # HTTP API handler
│   └── bootstrap.php
└── var/
    └── .gitkeep
```

## Configuration

Configuration is loaded from environment variables first, then optionally
overridden by `config.local.php`.

Supported keys:

- `MEDIA_WATCH_BASE_URL` — external base URL, default `https://v.sitename.org`
- `MEDIA_WATCH_DB_PATH` — SQLite path, default `var/media_watch.sqlite`
- `MEDIA_WATCH_MEDIA_ROOTS` — comma-separated allowlist of absolute media roots
- `MEDIA_WATCH_SITE_NAME` — page title prefix, default `Media Watch`
- `MEDIA_WATCH_API_TOKEN` — Bearer token for the registration HTTP API.
  Empty/unset disables `POST /api/register` and `DELETE /api/records/{id}`
  (they answer `503`).

Lite copies have their own group of keys (`lite_enabled`, `worker_token`,
`media_base`, the encode profile, queue limits). They are listed with comments
in `config.local.php.example` and in `AGENTS/ENV.md`.

To override locally:

```bash
cp config.local.php.example config.local.php
$EDITOR config.local.php
```

## Registering a Video

Use the CLI from the same host that has access to the media files:

```bash
php bin/register.php \
  --id=tt1160419-2026-04-23 \
  --file=/mnt/storage/Media/Video/Movie/Dune (2021)/Dune.mkv \
  --title="Дюна" \
  --description="Paul Atreides..." \
  --poster-url="https://image.tmdb.org/t/p/w500/abc.jpg" \
  --kind=movie
```

The script prints the stored record as JSON. Re-registering the same `id`
updates the metadata in place.

Delete a record:

```bash
php bin/delete.php --id=tt1160419-2026-04-23
```

## Registration HTTP API

For automation (e.g. the Telegram bot orchestrator), the same registry is
exposed over HTTP. Auth is a Bearer token — the API is disabled (`503`)
until `api_token` / `MEDIA_WATCH_API_TOKEN` is set.

### `POST /api/register`

Register one or many records from either a single file or a directory.

Request body (JSON):

```json
{
  "path": "/mnt/storage/Media/Video/Movie/Dune (2021)",
  "title": "Дюна",
  "kind": "movie",
  "imdb_id": "tt1160419",
  "description": "Paul Atreides…",
  "poster_url": "https://image.tmdb.org/t/p/w500/abc.jpg"
}
```

Behaviour:

- `path` is a **file** → registers exactly that file.
- `path` is a **directory** + `kind=movie` → picks the largest video file
  inside the directory, ignoring filenames containing `sample`.
- `path` is a **directory** + `kind=series` → recursively scans for video
  files, parses `S01E02` / `1x02` / `Season 1 Episode 2` from filenames
  and registers one record per episode. Files that don't match are
  reported as `warnings[]` and skipped.

Auto-generated id:

- base = `imdb_id` if it matches `tt\d{7,10}`, otherwise a slug from
  `title`;
- series episode → `<base>-sNNeMM`;
- on collision with a **different** file, a numeric suffix is appended
  (`-2`, `-3`, …); a re-register of the **same** path under the same id
  is idempotent (upsert).

Response (200):

```json
{
  "records": [
    {
      "id": "tt1160419",
      "title": "Дюна",
      "kind": "movie",
      "file_path": "/mnt/.../Dune.mkv",
      "season": null,
      "episode": null,
      "watch_url": "https://v.sitename.org/watch/tt1160419",
      "stream_url": "https://v.sitename.org/stream/tt1160419",
      "lite_status": "pending",
      "lite_mode": "encode"
    }
  ],
  "warnings": []
}
```

`lite_status` is `""` while lite copies are off. `pending` or `running` means
the link exists but the video is still being prepared (`lite_mode` tells how:
`remux` takes minutes, `encode` up to hours); `not_needed` and `ready` mean it
plays now; `failed` means no playable version could be made.

Common error codes: `401 unauthorized`, `400 invalid_argument`,
`400 invalid_json`, `400 no_records`, `503 api_disabled`.

Example call:

```bash
curl -sS -X POST https://v.sitename.org/api/register \
  -H "Authorization: Bearer $MEDIA_WATCH_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"path":"/mnt/.../Dune (2021)","title":"Дюна","kind":"movie","imdb_id":"tt1160419"}'
```

### `GET /api/records`

Lightweight — returns just the live list of registered ids:

```json
{ "ids": ["tt1160419", "yt-dQw4w9WgXcQ", "rt-6543210"] }
```

The bot polls this hourly and prunes any of its own watch links whose id has
disappeared here (e.g. dropped by `sweep-missing.php`).

### `DELETE /api/records/{id}`

Removes a single record. Returns `{ "id", "deleted": true|false }` (`404` when
the id was unknown).

With `?purge=1` it also removes the child records (`<id>-sNNeNN` episodes), their
share files and lite copies, and the folders the lite copies leave empty. The
answer adds `deleted_ids`, `shares_removed`, `lites_removed`.

### `GET /api/lite/status`

State of the lite-copy queue, for the bot (its token works here) and for
people:

```json
{
  "enabled": true,
  "queue_length": 3,
  "current": { "id": "rt-6843582", "title": "Дюна", "percent": 41.5, "fps": 47.0, "worker": "homepc", "eta_seconds": 1234 },
  "worker": { "name": "homepc", "last_seen": "2026-12-16T10:00:00+00:00", "seconds_ago": 12 },
  "records": { "rt-6843582": { "status": "running", "mode": "encode", "percent": 41.5, "error": "", "reason": "" } }
}
```

`records` is filled for the ids passed as `?ids=a,b,c`. The worker's own calls
(`claim`, `heartbeat`, `complete`, `fail`) are described in `AGENTS/SPEC.md`.

## Local Development

```bash
cp config.local.php.example config.local.php
php -S 127.0.0.1:8080 -t public
```

Then open:

- `http://127.0.0.1:8080/watch/<id>`
- `http://127.0.0.1:8080/stream/<id>`

The built-in PHP server ignores `.htaccess`, so for local dev use:

- `http://127.0.0.1:8080/watch.php?id=<id>`
- `http://127.0.0.1:8080/stream.php?id=<id>`

Apache rewrite rules are provided under `public/.htaccess` for deployment.

## Deployment

See [deploy/README.md](deploy/README.md). The intended host is the same one
that runs `rtorrent` and stores the downloaded video files.
