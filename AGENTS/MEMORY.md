# Memory

Durable repo-local facts NOT derivable from code, git history, or SPEC/STATE/HISTORY.
The ONLY agent memory store for this repo — read at session start; append a short
bullet when you learn something durable and commit it with the related change.
Cross-repo facts live in `../AGENTS/MEMORY.md` — don't duplicate them here.

MEMORY.md = durable facts; current state → STATE.md; iteration log → HISTORY.md.

## Project facts

- **Stereo AAC is mandatory for every copy the app makes** (lite copies and share
  files). Browsers play 5.1 AAC silent, so it is always `-c:a aac -b:a 192k -ac 2`
  regardless of source layout.
- **HEVC share files must be tagged `hvc1`.** ffmpeg writes a copied HEVC stream
  into MP4 as `hev1`; Safari on iPhone and iPad then plays the sound over a black
  frame. Found 2026-12-15 on `rt-6803897`: all 15 HEVC share files on the media
  host were `hev1`. Check a file with
  `ffprobe -v error -select_streams v:0 -show_entries stream=codec_tag_string -of csv=p=0 <file>`.
- **Telegram needs `og:video:width`/`og:video:height`.** Without them the inline
  player is refused and the link degrades to a plain card — `og:video` alone isn't
  enough. `@WebpageBot` must re-crawl after og tags change.
- **Robots meta uses `noindex` only — never `nofollow`.** `nofollow` kills the
  Telegram link preview entirely.
- **`X-Sendfile` is the only way to get a real `Content-Length` on downloads.**
  PHP-FPM streaming forces `Transfer-Encoding: chunked` (no Content-Length, no
  browser ETA); `mod_xsendfile` + `XSendFilePath /mnt/storage/Media` fixes it.
- Inline Telegram video limit is ~20 MB; larger files intentionally show only the
  og:image card.
- **Lite profile was approved by the owner on 2026-12-16:** 1080p, about 4 Mbit/s,
  roughly 3.5 GB for a 2-hour film; 720p was rejected. The fast copy for light
  sources (H.264 up to 6 Mbit/s) was approved the same day.
- **Encode speed measured 2026-12-16** with `libx264 -preset medium -crf 22`:
  `homesrv` (i3-4150T) 11 frames/s on 1080p H.264 and 8 on 4K HDR → 4.4 to 6 hours
  per 2-hour film, load average up to 10; `homepc` (Ryzen 7 7735HS) 75.7 and 47.6 →
  38 to 60 minutes. Reading the source over the 1 Gbit LAN took about 7 MB/s, so
  the network is not the limit.
- **`h264_amf` with `-preanalysis 1` hung on `homepc`.** Without it the GPU gave the
  same VMAF as x264 (85.0 vs 84.9) at twice the speed. GPU encoding is not used:
  one encoder keeps one command on every machine.
- **The media share forces user `www-data`** (`\\192.168.1.2\media` →
  `/mnt/storage/Media`, `force user = www-data`), so a file the worker writes from
  `homepc` belongs to `www-data` and the site can rename and chmod it.
- **A torrent client deletes only its own files.** After `rtorrent.remove` with
  data, the release folder survives if a `.lite.mp4` is in it; that is why purge
  and sweep remove the folders a lite copy leaves empty.
- **`mbstring` is not installed on the dev host**, and nothing says it is on
  `homesrv`. A page calling `mb_substr()` died with an empty 500.
