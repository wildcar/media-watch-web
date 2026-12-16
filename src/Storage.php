<?php

declare(strict_types=1);

final class MediaWatchStorage
{
    /** Extensions that play in modern browsers without conversion. */
    private const BROWSER_PLAYABLE_EXTS = ['mp4', 'm4v', 'webm', 'ogv', 'mov'];

    /** Video codecs we can carry into MP4 with `-c:v copy`. Anything else
     *  requires a full transcode, which the user explicitly opted out of. */
    private const REMUXABLE_VIDEO_CODECS = ['h264', 'hevc'];

    /** Audio codecs MP4 holds without transcode. Everything else gets
     *  re-encoded to AAC at remux time. */
    private const COPYABLE_AUDIO_CODECS = ['aac', 'mp3'];

    private PDO $pdo;
    /** @var list<string> */
    private array $mediaRoots;
    private string $shareDir;
    private ?MediaWatchLiteQueue $lite = null;

    /**
     * @param list<string> $mediaRoots
     */
    public function __construct(string $dbPath, array $mediaRoots = [], string $shareDir = '')
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create SQLite directory: ' . $dir);
        }

        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        // The queue is written by web requests, the timer and the remux
        // runner at once; wait for the write lock instead of failing.
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
        $this->mediaRoots = $mediaRoots;
        $this->shareDir = $shareDir;
        $this->ensureSchema();
    }

    public function attachLite(MediaWatchLiteQueue $lite): void
    {
        $this->lite = $lite;
    }

    public function lite(): MediaWatchLiteQueue
    {
        if ($this->lite === null) {
            throw new LogicException('Lite queue is not attached; build the storage through app_storage().');
        }
        return $this->lite;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return list<string> */
    public function mediaRoots(): array
    {
        return $this->mediaRoots;
    }

    public function get(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM records WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->mapRow($row) : null;
    }

    public function upsert(array $record): array
    {
        $id = trim((string) ($record['id'] ?? ''));
        $filePath = trim((string) ($record['file_path'] ?? ''));
        $title = trim((string) ($record['title'] ?? ''));

        if ($id === '') {
            throw new InvalidArgumentException('`id` is required.');
        }
        if ($title === '') {
            throw new InvalidArgumentException('`title` is required.');
        }

        $resolvedPath = $this->assertAllowedFile($filePath);
        $kindRaw = (string) ($record['kind'] ?? 'movie');
        $kind = match ($kindRaw) {
            'series' => 'series',
            'cartoon' => 'cartoon',
            default => 'movie',
        };
        $mimeType = trim((string) ($record['mime_type'] ?? ''));
        if ($mimeType === '') {
            $mimeType = $this->detectMimeType($resolvedPath);
        }

        if (MediaWatchLiteProfile::isLiteCopy($resolvedPath)) {
            throw new InvalidArgumentException('A lite copy cannot be registered as a record: ' . $resolvedPath);
        }

        $probe = $this->probeVideo($resolvedPath);
        $existing = $this->get($id);
        $liteOn = $this->lite !== null && $this->lite->enabled();
        if ($liteOn) {
            // With lite copies on, nothing new goes to Share/. A share
            // file made earlier for this very file keeps serving until
            // the lite copy replaces it; one made for another file is
            // stale and is dropped by the lite evaluation below.
            $sameFile = $existing !== null && $existing['file_path'] === $resolvedPath;
            $remux = [
                'status' => $sameFile ? $existing['remux_status'] : '',
                'share_path' => $sameFile ? $existing['share_path'] : '',
                'error' => $sameFile ? $existing['remux_error'] : '',
            ];
        } else {
            if ($existing !== null) {
                $this->lite?->forgetIfSourceChanged($existing, $resolvedPath);
            }
            $remux = $this->decideRemux($id, $resolvedPath, $probe);
        }

        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO records (
                id, file_path, title, description, poster_url, mime_type, kind,
                video_width, video_height, duration_seconds,
                share_path, remux_status, remux_error,
                created_at, updated_at
            ) VALUES (
                :id, :file_path, :title, :description, :poster_url, :mime_type, :kind,
                :video_width, :video_height, :duration_seconds,
                :share_path, :remux_status, :remux_error,
                :created_at, :updated_at
            )
            ON CONFLICT(id) DO UPDATE SET
                file_path = excluded.file_path,
                title = excluded.title,
                description = excluded.description,
                poster_url = excluded.poster_url,
                mime_type = excluded.mime_type,
                kind = excluded.kind,
                video_width = excluded.video_width,
                video_height = excluded.video_height,
                duration_seconds = excluded.duration_seconds,
                share_path = excluded.share_path,
                remux_status = excluded.remux_status,
                remux_error = excluded.remux_error,
                updated_at = excluded.updated_at'
        );

        $stmt->execute([
            ':id' => $id,
            ':file_path' => $resolvedPath,
            ':title' => $title,
            ':description' => trim((string) ($record['description'] ?? '')),
            ':poster_url' => trim((string) ($record['poster_url'] ?? '')),
            ':mime_type' => $mimeType,
            ':kind' => $kind,
            ':video_width' => $probe['width'],
            ':video_height' => $probe['height'],
            ':duration_seconds' => $probe['duration'],
            ':share_path' => $remux['share_path'],
            ':remux_status' => $remux['status'],
            ':remux_error' => $remux['error'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        if ($liteOn) {
            $this->lite->evaluate(
                $id,
                $existing,
                (int) ($record['lite_priority'] ?? 0),
                false,
                (string) ($record['lite_queued_at'] ?? '')
            );
        } elseif ($remux['status'] === 'pending') {
            $this->spawnRemuxWorker($id);
        }

        $stored = $this->get($id);
        if ($stored === null) {
            throw new RuntimeException('Failed to read back stored record.');
        }
        return $stored;
    }

    /**
     * List every episode-shaped record under a parent media id.
     *
     * The bot registers per-episode rows with composite ids like
     * `rt-5273137-s09e01`; the parent has no record of its own. The
     * series index page wants them ordered by season → episode and
     * with the season/episode parsed out so the template doesn't have
     * to repeat the regex. Returns an empty array when there are no
     * matching rows (caller renders a 404).
     *
     * @return list<array{
     *     id:string,title:string,watch_url:string,
     *     season:int,episode:int,
     *     duration_seconds:int,remux_status:string
     * }>
     */
    public function listSeriesEpisodes(string $parentId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT *
               FROM records
              WHERE id LIKE :prefix ESCAPE '\\'
              ORDER BY id"
        );
        // SQLite LIKE is case-insensitive on ASCII; prefix-anchor with
        // `<id>-s` to skip same-stem suffixes that might be added by
        // collision logic (`-2`, `-3`).
        $stmt->execute([':prefix' => $parentId . '-s%']);

        $out = [];
        foreach ($stmt as $row) {
            $id = (string) $row['id'];
            // Suffix shape: `<parent>-s<NN>e<NN>`. Anything else is
            // either a non-episode oddity or a different parent id that
            // happens to share the prefix; skip it.
            if (preg_match('/-s(\d{1,2})e(\d{1,3})$/i', $id, $m) !== 1) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'title' => (string) $row['title'],
                'season' => (int) $m[1],
                'episode' => (int) $m[2],
                'duration_seconds' => (int) $row['duration_seconds'],
                'remux_status' => (string) $row['remux_status'],
                'record' => $this->mapRow($row),
            ];
        }
        // Order: season ascending, then episode ascending.
        usort(
            $out,
            static fn(array $a, array $b): int => [$a['season'], $a['episode']] <=> [$b['season'], $b['episode']]
        );
        return $out;
    }

    /**
     * Drop every record whose ``file_path`` no longer exists on disk.
     * Also removes the matching share-mp4 (the remuxed copy under
     * `MEDIA_WATCH_SHARE_DIR`) so it doesn't dangle. Returns the list
     * of deleted record ids — useful for log / bot-side sync.
     *
     * @return list<string>
     */
    public function sweepMissing(): array
    {
        $deleted = [];
        $rows = $this->pdo->query('SELECT * FROM records')->fetchAll();
        foreach ($rows as $row) {
            $filePath = (string) $row['file_path'];
            if ($filePath !== '' && is_file($filePath)) {
                continue;
            }
            $id = (string) $row['id'];
            $sharePath = (string) ($row['share_path'] ?? '');
            if ($this->delete($id)) {
                $deleted[] = $id;
                if ($sharePath !== '' && is_file($sharePath)) {
                    @unlink($sharePath);
                }
                // The lite copy sits next to the original that is gone.
                $this->lite?->removeCopies($this->mapRow($row));
            }
        }
        return $deleted;
    }

    /**
     * Lightweight list of every record id. Used by the bot's periodic
     * sync to discover which on-disk files have already been swept by
     * a separate housekeeping run; it diffs the result against its
     * own ``watch_records`` and prunes anything no longer here.
     *
     * @return list<string>
     */
    public function listAllIds(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT id FROM records ORDER BY id') as $row) {
            $out[] = (string) $row['id'];
        }
        return $out;
    }

    /**
     * Delete a record *and everything derived from it*: with ``$cascade``
     * also every child id (``<id>-sNNeNN`` episodes, ``<id>-2`` collision
     * suffixes), and for each removed row its remuxed ``Share/<id>.mp4``.
     * Used when the source download itself is being deleted, so the share
     * copy must not linger until the hourly sweep.
     *
     * The lite copies next to the originals go too, and the folders they
     * leave empty (a torrent client deletes only its own files, so the
     * lite copy would otherwise keep the release folder alive).
     *
     * @return array{ids: list<string>, shares_removed: int, lites_removed: int}
     */
    public function purge(string $id, bool $cascade): array
    {
        $sql = 'SELECT * FROM records WHERE id = :id';
        $params = [':id' => $id];
        if ($cascade) {
            // substr() instead of LIKE: ids may contain `_`, a LIKE wildcard.
            $sql .= ' OR substr(id, 1, :n) = :prefix';
            $params[':n'] = strlen($id) + 1;
            $params[':prefix'] = $id . '-';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $ids = [];
        $shares = 0;
        $lites = 0;
        foreach ($stmt->fetchAll() as $row) {
            $rowId = (string) $row['id'];
            if (!$this->delete($rowId)) {
                continue;
            }
            $ids[] = $rowId;
            $sharePath = (string) ($row['share_path'] ?? '');
            if ($sharePath !== '' && is_file($sharePath) && @unlink($sharePath)) {
                $shares++;
            }
            if ($this->lite?->removeCopies($this->mapRow($row))) {
                $lites++;
            }
        }
        return ['ids' => $ids, 'shares_removed' => $shares, 'lites_removed' => $lites];
    }

    public function delete(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM records WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    private function ensureSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS records (
                id TEXT PRIMARY KEY,
                file_path TEXT NOT NULL,
                title TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT "",
                poster_url TEXT NOT NULL DEFAULT "",
                mime_type TEXT NOT NULL DEFAULT "application/octet-stream",
                kind TEXT NOT NULL DEFAULT "movie",
                video_width INTEGER NOT NULL DEFAULT 0,
                video_height INTEGER NOT NULL DEFAULT 0,
                duration_seconds INTEGER NOT NULL DEFAULT 0,
                share_path TEXT NOT NULL DEFAULT "",
                remux_status TEXT NOT NULL DEFAULT "",
                remux_error TEXT NOT NULL DEFAULT "",
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );

        // Idempotent migrations for older deploys. SQLite has no
        // IF NOT EXISTS for ADD COLUMN, so we probe table_info first.
        $columns = [];
        foreach ($this->pdo->query('PRAGMA table_info(records)') as $row) {
            $columns[(string) $row['name']] = true;
        }
        $migrations = [
            'video_width' => 'INTEGER NOT NULL DEFAULT 0',
            'video_height' => 'INTEGER NOT NULL DEFAULT 0',
            'duration_seconds' => 'INTEGER NOT NULL DEFAULT 0',
            'share_path' => 'TEXT NOT NULL DEFAULT ""',
            'remux_status' => 'TEXT NOT NULL DEFAULT ""',
            'remux_error' => 'TEXT NOT NULL DEFAULT ""',
            // Lite copies. `lite_status` '' means "never evaluated"
            // (registered before the feature or while it was off).
            'lite_status' => 'TEXT NOT NULL DEFAULT ""',
            'lite_mode' => 'TEXT NOT NULL DEFAULT ""',
            'lite_path' => 'TEXT NOT NULL DEFAULT ""',
            'lite_error' => 'TEXT NOT NULL DEFAULT ""',
            'lite_priority' => 'INTEGER NOT NULL DEFAULT 0',
            'lite_queued_at' => 'TEXT NOT NULL DEFAULT ""',
            'lite_attempts' => 'INTEGER NOT NULL DEFAULT 0',
            'lite_job_id' => 'TEXT NOT NULL DEFAULT ""',
            'lite_worker' => 'TEXT NOT NULL DEFAULT ""',
            'lite_lease_until' => 'INTEGER NOT NULL DEFAULT 0',
            'lite_started_at' => 'INTEGER NOT NULL DEFAULT 0',
            'lite_percent' => 'REAL NOT NULL DEFAULT 0',
            'lite_fps' => 'REAL NOT NULL DEFAULT 0',
            'source_size' => 'INTEGER NOT NULL DEFAULT 0',
            'source_mtime' => 'INTEGER NOT NULL DEFAULT 0',
        ];
        foreach ($migrations as $col => $defn) {
            if (!isset($columns[$col])) {
                $this->pdo->exec("ALTER TABLE records ADD COLUMN $col $defn");
            }
        }

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS lite_state (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )'
        );
    }

    /**
     * What `/watch/<id>` and `/stream/<id>?share=1` serve for a record.
     * Order: the lite copy, then the file in Share/ made by the old remux
     * worker, then the original when it is known to play — so no link
     * breaks while records move from Share/ to lite copies.
     *
     * Modes: `lite`, `share`, `original` (playable, `path` set), `pending`
     * (a copy is queued or being made), `failed`, `unplayable`.
     *
     * @param array<string,mixed> $record as returned by get()
     * @return array{mode:string,path:string,mime:string}
     */
    public function playback(array $record): array
    {
        $liteStatus = (string) ($record['lite_status'] ?? '');
        $remuxStatus = (string) ($record['remux_status'] ?? '');
        $litePath = (string) ($record['lite_path'] ?? '');
        $sharePath = (string) ($record['share_path'] ?? '');
        $filePath = (string) ($record['file_path'] ?? '');
        $mime = trim((string) ($record['mime_type'] ?? ''));

        if ($liteStatus === 'ready' && $litePath !== '' && is_file($litePath)) {
            return ['mode' => 'lite', 'path' => $litePath, 'mime' => 'video/mp4'];
        }
        if ($remuxStatus === 'ready' && $sharePath !== '' && is_file($sharePath)) {
            return ['mode' => 'share', 'path' => $sharePath, 'mime' => 'video/mp4'];
        }
        $original = ['mode' => 'original', 'path' => $filePath, 'mime' => $mime !== '' ? $mime : 'video/mp4'];
        if ($liteStatus === 'not_needed') {
            return $original;
        }
        // Registered under the old rule "this extension plays as it is".
        // Such a record keeps playing its original while its lite copy is
        // queued, exactly as it did before.
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $legacyPlayable = $remuxStatus === 'not_needed'
            || ($liteStatus === '' && in_array($ext, self::BROWSER_PLAYABLE_EXTS, true));
        if ($legacyPlayable) {
            return $original;
        }
        if (in_array($liteStatus, ['pending', 'running'], true)
            || ($liteStatus === '' && in_array($remuxStatus, ['pending', 'running'], true))) {
            return ['mode' => 'pending', 'path' => '', 'mime' => ''];
        }
        if ($liteStatus === 'failed') {
            return ['mode' => 'failed', 'path' => '', 'mime' => ''];
        }
        return ['mode' => 'unplayable', 'path' => '', 'mime' => ''];
    }

    /**
     * Run ffprobe and pull width / height / duration / video codec /
     * audio codecs. Failures are non-fatal — we just return zeros and
     * empty codec strings so the record still stores.
     *
     * @return array{width:int,height:int,duration:int,video_codec:string,audio_codecs:list<string>}
     */
    public function probeVideo(string $path): array
    {
        $blank = ['width' => 0, 'height' => 0, 'duration' => 0, 'video_codec' => '', 'audio_codecs' => []];
        $cmd = sprintf(
            'ffprobe -v error -of json -show_entries '
            . 'stream=index,codec_type,codec_name,width,height '
            . '-show_entries format=duration %s 2>/dev/null',
            escapeshellarg($path)
        );
        $output = @shell_exec($cmd);
        if (!is_string($output) || $output === '') {
            return $blank;
        }
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            return $blank;
        }

        $videoCodec = '';
        $width = 0;
        $height = 0;
        $audioCodecs = [];
        foreach (($decoded['streams'] ?? []) as $stream) {
            $type = (string) ($stream['codec_type'] ?? '');
            $name = strtolower((string) ($stream['codec_name'] ?? ''));
            if ($type === 'video' && $videoCodec === '') {
                $videoCodec = $name;
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
            } elseif ($type === 'audio') {
                $audioCodecs[] = $name;
            }
        }
        $duration = (float) ($decoded['format']['duration'] ?? 0);
        return [
            'width' => $width,
            'height' => $height,
            'duration' => (int) round($duration),
            'video_codec' => $videoCodec,
            'audio_codecs' => $audioCodecs,
        ];
    }

    /**
     * Pick the remux status for a freshly-registered record:
     *
     * - `not_needed` — original plays in the browser, no work required.
     * - `pending`    — the source video codec is H.264/HEVC, so we can
     *                  carry it into MP4 unchanged. A worker spawn is
     *                  expected immediately after upsert.
     * - `failed`     — neither original-playable nor remuxable.
     *
     * @param array{video_codec:string,audio_codecs:list<string>} $probe
     * @return array{status:string,share_path:string,error:string}
     */
    private function decideRemux(string $id, string $resolvedPath, array $probe): array
    {
        $ext = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
        if (in_array($ext, self::BROWSER_PLAYABLE_EXTS, true)) {
            return ['status' => 'not_needed', 'share_path' => '', 'error' => ''];
        }

        if ($probe['video_codec'] === '') {
            return [
                'status' => 'failed',
                'share_path' => '',
                'error' => 'ffprobe could not identify a video stream',
            ];
        }
        if (!in_array($probe['video_codec'], self::REMUXABLE_VIDEO_CODECS, true)) {
            return [
                'status' => 'failed',
                'share_path' => '',
                'error' => sprintf(
                    'video codec "%s" cannot be remuxed to mp4 without full re-encoding',
                    $probe['video_codec']
                ),
            ];
        }

        if ($this->shareDir === '') {
            return [
                'status' => 'failed',
                'share_path' => '',
                'error' => 'share_dir is not configured',
            ];
        }

        $sharePath = $this->shareDir . DIRECTORY_SEPARATOR . $id . '.mp4';

        // If a previous run already produced the share file, reuse it
        // verbatim — re-spawning the remux worker on every re-register
        // would otherwise stomp on a perfectly good output and waste
        // an hour of ffmpeg on big releases.
        if (is_file($sharePath) && filesize($sharePath) > 0) {
            return ['status' => 'ready', 'share_path' => $sharePath, 'error' => ''];
        }

        return ['status' => 'pending', 'share_path' => $sharePath, 'error' => ''];
    }

    /**
     * Decide whether the source audio can ride along with `-c:a copy` or
     * whether we need to transcode every audio stream to AAC. Returns
     * either "copy" or "aac".
     *
     * @param list<string> $audioCodecs
     */
    public function audioStrategy(array $audioCodecs): string
    {
        if ($audioCodecs === []) {
            return 'copy';
        }
        foreach ($audioCodecs as $codec) {
            if (!in_array($codec, self::COPYABLE_AUDIO_CODECS, true)) {
                return 'aac';
            }
        }
        return 'copy';
    }

    /**
     * MP4 sample-entry tag a share file must carry for the given video
     * codec, or '' when ffmpeg's default is fine.
     *
     * ffmpeg tags copied HEVC as `hev1`. Apple players (Safari, iOS,
     * iPadOS, tvOS) open HEVC in MP4 only as `hvc1`; a `hev1` file gives
     * them a black frame with working sound. H.264 (`avc1`) needs nothing.
     */
    public function shareVideoTag(string $videoCodec): string
    {
        return strtolower($videoCodec) === 'hevc' ? 'hvc1' : '';
    }

    /**
     * Codec name and container tag of the first video stream, both
     * lower-case; empty strings when ffprobe cannot read the file.
     *
     * @return array{codec:string,tag:string}
     */
    public function probeVideoTag(string $path): array
    {
        $cmd = sprintf(
            'ffprobe -v error -select_streams v:0 -of json '
            . '-show_entries stream=codec_name,codec_tag_string %s 2>/dev/null',
            escapeshellarg($path)
        );
        $output = @shell_exec($cmd);
        $decoded = is_string($output) ? json_decode($output, true) : null;
        $stream = is_array($decoded) ? ($decoded['streams'][0] ?? []) : [];
        return [
            'codec' => strtolower((string) ($stream['codec_name'] ?? '')),
            'tag' => strtolower((string) ($stream['codec_tag_string'] ?? '')),
        ];
    }

    public function setRemuxRunning(string $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE records SET remux_status = "running", remux_error = "", updated_at = :u WHERE id = :id'
        );
        $stmt->execute([':u' => gmdate('c'), ':id' => $id]);
    }

    public function setRemuxReady(string $id, string $sharePath): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE records SET remux_status = "ready", share_path = :p, remux_error = "", updated_at = :u WHERE id = :id'
        );
        $stmt->execute([':u' => gmdate('c'), ':p' => $sharePath, ':id' => $id]);
    }

    public function setRemuxFailed(string $id, string $error): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE records SET remux_status = "failed", remux_error = :e, updated_at = :u WHERE id = :id'
        );
        $stmt->execute([':u' => gmdate('c'), ':e' => $error, ':id' => $id]);
    }

    public function setProbe(string $id, int $width, int $height, int $duration): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE records
                SET video_width = :w, video_height = :h, duration_seconds = :d, updated_at = :u
              WHERE id = :id'
        );
        $stmt->execute([
            ':w' => $width,
            ':h' => $height,
            ':d' => $duration,
            ':u' => gmdate('c'),
            ':id' => $id,
        ]);
    }

    /**
     * @return list<array{id:string,file_path:string}>
     */
    public function listMissingDimensions(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT id, file_path FROM records WHERE video_width = 0 OR video_height = 0') as $row) {
            $out[] = ['id' => (string) $row['id'], 'file_path' => (string) $row['file_path']];
        }
        return $out;
    }

    /**
     * @return list<array{id:string,file_path:string,share_path:string,remux_status:string}>
     */
    public function listAllForRemuxAudit(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT id, file_path, share_path, remux_status FROM records') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'file_path' => (string) $row['file_path'],
                'share_path' => (string) $row['share_path'],
                'remux_status' => (string) $row['remux_status'],
            ];
        }
        return $out;
    }

    /**
     * Re-evaluate remux status for an existing record: useful for
     * backfilling rows that were registered before the remux feature
     * shipped. Does not spawn a worker — caller decides.
     */
    public function reapplyRemuxDecision(string $id): array
    {
        $record = $this->get($id);
        if ($record === null) {
            throw new RuntimeException('No such record: ' . $id);
        }
        $probe = $this->probeVideo((string) $record['file_path']);
        $decision = $this->decideRemux($id, (string) $record['file_path'], $probe);
        $stmt = $this->pdo->prepare(
            'UPDATE records SET share_path = :p, remux_status = :s, remux_error = :e, updated_at = :u WHERE id = :id'
        );
        $stmt->execute([
            ':p' => $decision['share_path'],
            ':s' => $decision['status'],
            ':e' => $decision['error'],
            ':u' => gmdate('c'),
            ':id' => $id,
        ]);
        return $decision;
    }

    public function spawnRemuxWorker(string $id): void
    {
        $worker = dirname(__DIR__) . '/bin/remux-worker.php';
        if (!is_file($worker)) {
            $this->setRemuxFailed($id, 'remux-worker.php is missing');
            return;
        }
        $php = getenv('MEDIA_WATCH_PHP_CLI') ?: '/usr/bin/php';
        $cmd = sprintf(
            'nohup %s %s %s > /dev/null 2>&1 &',
            escapeshellarg($php),
            escapeshellarg($worker),
            escapeshellarg($id)
        );
        // proc_open with `bypass_shell` would be cleaner, but we need
        // shell-level `&` to detach. Closing stdio + nohup is enough on
        // Linux for the parent (PHP-FPM request) to finish without
        // waiting on the worker.
        @exec($cmd);
    }

    private function assertAllowedFile(string $path): string
    {
        if ($path === '') {
            throw new InvalidArgumentException('`file_path` is required.');
        }

        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved)) {
            throw new InvalidArgumentException('File does not exist: ' . $path);
        }

        if ($this->mediaRoots !== []) {
            foreach ($this->mediaRoots as $root) {
                $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if (str_starts_with($resolved, $prefix) || $resolved === $root) {
                    return $resolved;
                }
            }

            throw new InvalidArgumentException(
                'File is outside MEDIA_WATCH_MEDIA_ROOTS: ' . $resolved
            );
        }

        return $resolved;
    }

    private function detectMimeType(string $path): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return 'application/octet-stream';
        }

        $mime = finfo_file($finfo, $path);
        finfo_close($finfo);
        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /** @internal shared with MediaWatchLiteQueue */
    public function mapRow(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'file_path' => (string) ($row['file_path'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'poster_url' => (string) ($row['poster_url'] ?? ''),
            'mime_type' => (string) ($row['mime_type'] ?? 'application/octet-stream'),
            'kind' => (string) ($row['kind'] ?? 'movie'),
            'video_width' => (int) ($row['video_width'] ?? 0),
            'video_height' => (int) ($row['video_height'] ?? 0),
            'duration_seconds' => (int) ($row['duration_seconds'] ?? 0),
            'share_path' => (string) ($row['share_path'] ?? ''),
            'remux_status' => (string) ($row['remux_status'] ?? ''),
            'remux_error' => (string) ($row['remux_error'] ?? ''),
            'lite_status' => (string) ($row['lite_status'] ?? ''),
            'lite_mode' => (string) ($row['lite_mode'] ?? ''),
            'lite_path' => (string) ($row['lite_path'] ?? ''),
            'lite_error' => (string) ($row['lite_error'] ?? ''),
            'lite_priority' => (int) ($row['lite_priority'] ?? 0),
            'lite_queued_at' => (string) ($row['lite_queued_at'] ?? ''),
            'lite_attempts' => (int) ($row['lite_attempts'] ?? 0),
            'lite_job_id' => (string) ($row['lite_job_id'] ?? ''),
            'lite_worker' => (string) ($row['lite_worker'] ?? ''),
            'lite_lease_until' => (int) ($row['lite_lease_until'] ?? 0),
            'lite_started_at' => (int) ($row['lite_started_at'] ?? 0),
            'lite_percent' => (float) ($row['lite_percent'] ?? 0),
            'lite_fps' => (float) ($row['lite_fps'] ?? 0),
            'source_size' => (int) ($row['source_size'] ?? 0),
            'source_mtime' => (int) ($row['source_mtime'] ?? 0),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }
}
