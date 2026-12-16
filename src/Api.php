<?php

declare(strict_types=1);

/**
 * HTTP registration API surface used by the Telegram bot orchestrator.
 *
 * Endpoints:
 *   POST   /api/register           — register one or many records from a path
 *   DELETE /api/records/{id}       — remove a single record
 *
 * Auth: Bearer token (`api_token` in config.local.php or
 * `MEDIA_WATCH_API_TOKEN` env). Endpoint returns 503 if no token is
 * configured — refusing to run as an open relay.
 *
 * Lite-copy queue (see AGENTS/SPEC.md, "Lite copies"):
 *   GET    /api/lite/status                  — queue state; bot or worker token
 *   POST   /api/lite/claim                   — worker asks for a job
 *   POST   /api/lite/jobs/{job}/heartbeat    — worker reports progress
 *   POST   /api/lite/jobs/{job}/complete     — worker finished the file
 *   POST   /api/lite/jobs/{job}/fail         — worker gave up
 * The four worker calls take the worker's own token (`worker_token` /
 * `MEDIA_WATCH_WORKER_TOKEN`) and answer 503 while it is empty.
 */
final class MediaWatchApi
{
    private const VIDEO_EXTENSIONS = [
        'mkv', 'mp4', 'avi', 'mov', 'm4v', 'webm',
        'ts', 'm2ts', 'mpg', 'mpeg', 'wmv', 'flv',
    ];

    /**
     * Composite media id format: `<source>-<id>`. The bot is the source
     * of truth — it picks the prefix at registration time so different
     * release sources of the same movie don't collide on a single PK.
     *
     *   imdb-tt1234567   — IMDb-only references (rare; bot prefers rt- when there's a torrent)
     *   rt-6843582       — rutracker topic id (default for any rutracker download)
     *   yt-dQw4w9WgXcQ   — YouTube video id
     *   dl-a1b2c3d4e5f6  — generic yt-dlp source (Vimeo / Twitch / TikTok / …),
     *                      sha1(canonical_url) truncated to 12 hex chars by the bot.
     */
    private const MEDIA_ID_REGEX =
        '/^(imdb-tt\d{7,10}|rt-\d+|yt-[A-Za-z0-9_-]{6,32}|dl-[a-f0-9]{12})$/';

    /** Tried in order; first hit wins. Capture order: season, episode. */
    private const EPISODE_PATTERNS = [
        '/(?:^|[._\-\s\[(])s(\d{1,2})\s*[\.\s_\-]?\s*e(\d{1,3})(?:[\.\s_\-\])]|$)/i',
        '/(?:^|[._\-\s\[(])(\d{1,2})x(\d{1,3})(?:[\.\s_\-\])]|$)/i',
        '/season[\s_\-]?(\d{1,2}).{0,12}episode[\s_\-]?(\d{1,3})/i',
    ];

    /** Season-from-folder fallback: rutracker uploads commonly bury the
     *  season in the directory name («Сезон 9», «Season 9», «S09»…) and
     *  number episodes raw inside the folder («01. The One Where…mkv»).
     *  Matched against any directory component between the root path and
     *  the file. */
    private const SEASON_DIR_PATTERN =
        '/(?:^|[\s_\-])(?:сезон|season|s)\s*[\-_]?\s*(\d{1,2})(?:[\s_\-]|$)/iu';

    /** Episode-from-filename fallback when no SxxEyy marker is present:
     *  matches a leading number, optionally followed by a range partner
     *  (`23-24. The One in Barbados.mkv`). Range markers compress to the
     *  first episode — picking 23 here means a 23-24 double-episode loses
     *  its dedicated S09E24 link, but it's still reachable from the S09E23
     *  watch page; the alternative (skip the file) is worse. */
    private const EPISODE_FILE_PATTERN =
        '/^\s*(\d{1,3})(?:\s*[-–]\s*\d{1,3})?[.\s_\-]/u';

    /** @param array<string,mixed> $config */
    public function __construct(
        private MediaWatchStorage $storage,
        private array $config,
    ) {}

    public function handle(string $method, string $path): void
    {
        $this->emitJsonHeaders();

        if (str_starts_with($path, '/api/lite/')) {
            $this->handleLite($method, rtrim($path, '/'));
            return;
        }

        $token = (string) ($this->config['api_token'] ?? '');
        if ($token === '') {
            $this->respond(503, ['error' => 'api_disabled', 'message' => 'API token is not configured']);
            return;
        }

        if (!$this->authorize($token)) {
            $this->respond(401, ['error' => 'unauthorized', 'message' => 'Invalid or missing bearer token']);
            return;
        }

        if ($method === 'POST' && $path === '/api/register') {
            $this->handleRegister();
            return;
        }

        if ($method === 'GET' && $path === '/api/records') {
            $this->handleListIds();
            return;
        }

        if ($method === 'DELETE' && preg_match('#^/api/records/([^/]+)/?$#', $path, $m) === 1) {
            $this->handleDelete(rawurldecode($m[1]));
            return;
        }

        $this->respond(404, ['error' => 'not_found', 'message' => 'Unknown endpoint']);
    }

    private function authorize(string $expectedToken): bool
    {
        $header = $this->bearerHeader();
        if ($header === null) {
            return false;
        }
        return hash_equals($expectedToken, $header);
    }

    /**
     * The lite-copy queue. The worker has its own token and can do
     * nothing but work the queue; the bot's token only reads the state.
     */
    private function handleLite(string $method, string $path): void
    {
        $bearer = $this->bearerHeader();
        $apiToken = (string) ($this->config['api_token'] ?? '');
        $workerToken = (string) ($this->config['worker_token'] ?? '');
        $isBot = $apiToken !== '' && $bearer !== null && hash_equals($apiToken, $bearer);
        $isWorker = $workerToken !== '' && $bearer !== null && hash_equals($workerToken, $bearer);
        $queue = $this->storage->lite();

        if ($method === 'GET' && $path === '/api/lite/status') {
            if ($apiToken === '' && $workerToken === '') {
                $this->respond(503, ['error' => 'api_disabled', 'message' => 'API token is not configured']);
                return;
            }
            if (!$isBot && !$isWorker) {
                $this->respond(401, ['error' => 'unauthorized', 'message' => 'Invalid or missing bearer token']);
                return;
            }
            $ids = null;
            if (isset($_GET['ids']) && is_string($_GET['ids'])) {
                $ids = array_values(array_filter(array_map('trim', explode(',', $_GET['ids'])), 'strlen'));
            }
            $this->respond(200, $queue->status($ids));
            return;
        }

        if ($workerToken === '') {
            $this->respond(503, ['error' => 'lite_api_disabled', 'message' => 'Worker token is not configured']);
            return;
        }
        if (!$isWorker) {
            $this->respond(401, ['error' => 'unauthorized', 'message' => 'Invalid or missing worker token']);
            return;
        }
        if ($method !== 'POST') {
            $this->respond(404, ['error' => 'not_found', 'message' => 'Unknown endpoint']);
            return;
        }
        $body = $this->readJsonBody() ?? [];

        if ($path === '/api/lite/claim') {
            $worker = $this->workerName($body['worker'] ?? '');
            $queue->touchWorker($worker);
            $job = $queue->claim($worker, true);
            if ($job === null) {
                http_response_code(204);
                return;
            }
            $this->respond(200, [
                'job_id' => $job['job_id'],
                'record_id' => $job['id'],
                // Relative to the media share, always with forward
                // slashes; the worker joins them onto its own mount.
                'source' => $job['source_rel'],
                'output' => $job['output_rel'],
                'argv' => $job['argv'],
                'duration_seconds' => $job['duration_seconds'],
                'lease_seconds' => $job['lease_seconds'],
            ]);
            return;
        }

        if (preg_match('#^/api/lite/jobs/([a-f0-9]{8,64})/(heartbeat|complete|fail)$#', $path, $m) !== 1) {
            $this->respond(404, ['error' => 'not_found', 'message' => 'Unknown endpoint']);
            return;
        }
        [, $jobId, $action] = $m;
        $lost = ['error' => 'job_lost', 'message' => 'The job is not held under this id; stop working on it'];

        if ($action === 'heartbeat') {
            $ok = $queue->heartbeat($jobId, (float) ($body['percent'] ?? 0), (float) ($body['fps'] ?? 0));
            if ($ok) {
                $queue->touchWorker(is_string($body['worker'] ?? null) ? $this->workerName($body['worker']) : '');
            }
            $this->respond($ok ? 200 : 409, $ok ? ['ok' => true, 'lease_seconds' => $queue->leaseSeconds()] : $lost);
            return;
        }
        if ($action === 'fail') {
            $ok = $queue->fail($jobId, (string) ($body['error'] ?? ''));
            $this->respond($ok ? 200 : 409, $ok ? ['ok' => true] : $lost);
            return;
        }
        $done = $queue->complete($jobId);
        match ($done['code']) {
            200 => $this->respond(200, ['ok' => true, 'status' => 'ready', 'record_id' => $done['id']]),
            422 => $this->respond(422, [
                'error' => 'verification_failed',
                'message' => $done['error'],
                'record_id' => $done['id'],
            ]),
            default => $this->respond(409, $lost),
        };
    }

    /** A worker's display name: short, printable, never one of ours. */
    private function workerName(mixed $raw): string
    {
        $name = is_string($raw) ? preg_replace('/[^A-Za-z0-9._-]/', '', $raw) : '';
        $name = substr((string) $name, 0, 40);
        if ($name === '') {
            $name = 'worker';
        }
        $reserved = [MediaWatchLiteQueue::LOCAL_WORKER, MediaWatchLiteQueue::REMUX_WORKER];
        return in_array($name, $reserved, true) ? 'worker-' . $name : $name;
    }

    private function bearerHeader(): ?string
    {
        $raw = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        if (preg_match('/^Bearer\s+(.+)$/i', $raw, $m) !== 1) {
            return null;
        }
        return trim($m[1]);
    }

    private function handleRegister(): void
    {
        $body = $this->readJsonBody();
        if ($body === null) {
            $this->respond(400, ['error' => 'invalid_json', 'message' => 'Request body must be valid JSON']);
            return;
        }

        $path = trim((string) ($body['path'] ?? ''));
        $title = trim((string) ($body['title'] ?? ''));
        $kindRaw = (string) ($body['kind'] ?? 'movie');
        // Series gets per-episode parsing; cartoon and movie share the
        // single-file path. Anything else falls back to movie.
        $kind = match ($kindRaw) {
            'series' => 'series',
            'cartoon' => 'cartoon',
            default => 'movie',
        };
        $mediaId = trim((string) ($body['media_id'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $posterUrl = trim((string) ($body['poster_url'] ?? ''));
        $mimeType = trim((string) ($body['mime_type'] ?? ''));

        if ($path === '' || $title === '' || $mediaId === '') {
            $this->respond(400, ['error' => 'invalid_argument', 'message' => '`path`, `title` and `media_id` are required']);
            return;
        }
        if (preg_match(self::MEDIA_ID_REGEX, $mediaId) !== 1) {
            $this->respond(400, [
                'error' => 'invalid_argument',
                'message' => '`media_id` must match <source>-<id> with source in {imdb,rt,yt}',
            ]);
            return;
        }

        $resolved = realpath($path);
        if ($resolved === false) {
            $this->respond(400, ['error' => 'invalid_argument', 'message' => 'Path does not exist: ' . $path]);
            return;
        }

        try {
            $files = is_dir($resolved)
                ? $this->collectFromDirectory($resolved, $kind)
                : [$this->collectFromFile($resolved)];
        } catch (RuntimeException $e) {
            $this->respond(400, ['error' => 'invalid_argument', 'message' => $e->getMessage()]);
            return;
        }

        $warnings = [];
        $records = [];
        $baseId = $mediaId;
        // Every file of this call joins the lite queue at the same moment;
        // within it the order is by id, so episodes are encoded in sequence.
        $queuedAt = gmdate('Y-m-d\TH:i:s\Z');

        foreach ($files as $entry) {
            if (isset($entry['warning'])) {
                $warnings[] = $entry['warning'];
                continue;
            }

            $file = $entry['file'];
            $season = $entry['season'] ?? null;
            $episode = $entry['episode'] ?? null;

            // Defensive: even when the bot called us with kind=movie /
            // cartoon, if the filename carries an SxxEyy marker we treat
            // the file as a series episode and suffix the id accordingly.
            // Otherwise a series the bot misclassified (e.g. metadata MCP
            // returned `movie` for a one-episode tease) lands as
            // `<media_id>` without the `-sNNeNN` suffix and merges with
            // any other movie under the same parent id.
            if ($kind !== 'series' && ($season === null || $episode === null)) {
                $parsed = $this->parseEpisode(basename($file));
                if ($parsed !== null) {
                    [$season, $episode] = $parsed;
                }
            }
            $isEpisode = $season !== null && $episode !== null;

            if ($kind === 'series' && !$isEpisode) {
                $warnings[] = sprintf('skipped: %s (no SxxEyy marker)', basename($file));
                continue;
            }

            $idCandidate = $isEpisode
                ? sprintf('%s-s%02de%02d', $baseId, $season, $episode)
                : $baseId;

            try {
                $id = $this->allocateId($idCandidate, $file);
            } catch (RuntimeException $e) {
                $warnings[] = sprintf('skipped: %s (%s)', basename($file), $e->getMessage());
                continue;
            }

            $entryTitle = $isEpisode
                ? sprintf('%s — S%02dE%02d', $title, $season, $episode)
                : $title;

            try {
                $stored = $this->storage->upsert([
                    'id' => $id,
                    'file_path' => $file,
                    'title' => $entryTitle,
                    'description' => $description,
                    'poster_url' => $posterUrl,
                    'kind' => $kind,
                    'mime_type' => $mimeType,
                    'lite_queued_at' => $queuedAt,
                ]);
            } catch (Throwable $e) {
                $warnings[] = sprintf('failed: %s (%s)', basename($file), $e->getMessage());
                continue;
            }

            $records[] = [
                'id' => $stored['id'],
                'title' => $stored['title'],
                'kind' => $stored['kind'],
                'file_path' => $stored['file_path'],
                'season' => $season,
                'episode' => $episode,
                'watch_url' => full_url('/watch/' . rawurlencode($stored['id'])),
                'stream_url' => full_url('/stream/' . rawurlencode($stored['id'])),
                // '' while lite copies are off. `pending` / `running`:
                // the link exists but the video is still being prepared.
                'lite_status' => $stored['lite_status'],
                'lite_mode' => $stored['lite_mode'],
            ];
        }

        if ($records === []) {
            $this->respond(400, [
                'error' => 'no_records',
                'message' => 'No registrable media files were found at the given path',
                'warnings' => $warnings,
            ]);
            return;
        }

        $this->respond(200, ['records' => $records, 'warnings' => $warnings]);
    }

    private function handleListIds(): void
    {
        // Lightweight: just the id list, no payload bloat. The bot
        // diffs this against its own ``watch_records`` and prunes any
        // entries the sweep already removed here.
        $this->respond(200, ['ids' => $this->storage->listAllIds()]);
    }

    private function handleDelete(string $id): void
    {
        $id = trim($id);
        if ($id === '') {
            $this->respond(400, ['error' => 'invalid_argument', 'message' => '`id` is required']);
            return;
        }
        // ?purge=1 also removes child records (series episodes) and the
        // remuxed share mp4s — the bot sends it when the download's files
        // are being deleted. Plain DELETE keeps the old row-only semantics.
        $purge = filter_var($_GET['purge'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($purge) {
            $result = $this->storage->purge($id, true);
            $deleted = $result['ids'] !== [];
            $this->respond($deleted ? 200 : 404, [
                'id' => $id,
                'deleted' => $deleted,
                'deleted_ids' => $result['ids'],
                'shares_removed' => $result['shares_removed'],
                'lites_removed' => $result['lites_removed'],
            ]);
            return;
        }
        $deleted = $this->storage->delete($id);
        $this->respond($deleted ? 200 : 404, [
            'id' => $id,
            'deleted' => $deleted,
        ]);
    }

    /**
     * @return list<array{file:string,season:?int,episode:?int}|array{warning:string}>
     */
    private function collectFromDirectory(string $directory, string $kind): array
    {
        $files = $this->scanVideoFiles($directory);
        if ($files === []) {
            throw new RuntimeException('No video files found in ' . $directory);
        }

        // Cartoons share the movie codepath (single biggest file in the
        // directory wins, no episode parsing). Series goes through the
        // per-episode loop below.
        if ($kind !== 'series') {
            usort($files, static fn(array $a, array $b): int => $b['size'] <=> $a['size']);
            return [['file' => $files[0]['path'], 'season' => null, 'episode' => null]];
        }

        $out = [];
        foreach ($files as $f) {
            $parsed = $this->parseEpisode(basename($f['path']))
                ?? $this->parseEpisodeFromPath($directory, $f['path']);
            if ($parsed === null) {
                $out[] = ['warning' => sprintf('skipped: %s (no SxxEyy marker)', basename($f['path']))];
                continue;
            }
            $out[] = ['file' => $f['path'], 'season' => $parsed[0], 'episode' => $parsed[1]];
        }
        return $out;
    }

    /**
     * Fallback episode parser for releases that bury the season in a
     * directory name («Сезон 9 / 01. The One Where….mkv») and number
     * episodes raw in the filename. Walks parent directories from the
     * file up to (but not including) the registration root, picking the
     * deepest matching season — that way nested layouts like
     * `Druzya/Сезон 9/01.mkv` find season 9, not the parent's «Friends».
     *
     * @return array{0:int,1:int}|null
     */
    private function parseEpisodeFromPath(string $rootDir, string $filePath): ?array
    {
        $epMatch = preg_match(self::EPISODE_FILE_PATTERN, basename($filePath), $em);
        if ($epMatch !== 1) {
            return null;
        }
        $episode = (int) $em[1];
        if ($episode <= 0) {
            return null;
        }

        $rel = ltrim(substr($filePath, strlen($rootDir)), DIRECTORY_SEPARATOR);
        $parts = explode(DIRECTORY_SEPARATOR, $rel);
        array_pop($parts); // drop filename, leaving the chain *under* rootDir
        // Walk inwards-out: deepest dir first, then rootDir itself. The
        // bot often passes a season-named directory directly as the root
        // (e.g. `…/Друзья (1994)/Сезон 9`), so we have to consider its
        // basename too — otherwise that case never matches.
        $candidates = array_reverse($parts);
        $candidates[] = basename($rootDir);
        foreach ($candidates as $candidate) {
            if (preg_match(self::SEASON_DIR_PATTERN, $candidate, $m) === 1) {
                $season = (int) $m[1];
                if ($season > 0 && $season <= 99) {
                    return [$season, $episode];
                }
            }
        }
        return null;
    }

    /**
     * @return array{file:string,season:?int,episode:?int}
     */
    private function collectFromFile(string $file): array
    {
        if (!$this->isVideoFile($file)) {
            throw new RuntimeException('Not a recognized video file: ' . $file);
        }
        if (MediaWatchLiteProfile::isLiteCopy($file)) {
            throw new RuntimeException('A lite copy cannot be registered, register its original: ' . $file);
        }
        $parsed = $this->parseEpisode(basename($file));
        return [
            'file' => $file,
            'season' => $parsed[0] ?? null,
            'episode' => $parsed[1] ?? null,
        ];
    }

    /**
     * @return list<array{path:string,size:int}>
     */
    private function scanVideoFiles(string $directory): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        $out = [];
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
                continue;
            }
            $path = $entry->getPathname();
            if (!$this->isVideoFile($path)) {
                continue;
            }
            // `<name>.lite.mp4` is this app's own copy of the file next
            // to it. Counted as a video it would register twice: as the
            // movie's "largest file" rival or as a `-2` twin of an episode.
            if (MediaWatchLiteProfile::isLiteCopy($path)) {
                continue;
            }
            if ($this->looksLikeSample($path, $directory)) {
                continue;
            }
            $out[] = ['path' => $path, 'size' => (int) $entry->getSize()];
        }
        return $out;
    }

    /**
     * "Sample" detection: trip on a directory component named `sample`/
     * `samples`, or on the token `sample` appearing in the filename in
     * any position **other than the first** — leading "Sample.Movie…"
     * is a real title and must be kept.
     */
    private function looksLikeSample(string $path, string $rootDir): bool
    {
        $rel = ltrim(substr($path, strlen($rootDir)), DIRECTORY_SEPARATOR);
        $parts = explode(DIRECTORY_SEPARATOR, $rel);
        $filename = array_pop($parts);
        foreach ($parts as $dir) {
            if (strcasecmp($dir, 'sample') === 0 || strcasecmp($dir, 'samples') === 0) {
                return true;
            }
        }
        $stem = pathinfo((string) $filename, PATHINFO_FILENAME);
        $tokens = preg_split('/[._\-\s]+/', $stem) ?: [];
        foreach ($tokens as $i => $t) {
            if ($i > 0 && strcasecmp($t, 'sample') === 0) {
                return true;
            }
        }
        return false;
    }

    private function isVideoFile(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return $ext !== '' && in_array($ext, self::VIDEO_EXTENSIONS, true);
    }

    /**
     * @return array{0:int,1:int}|null
     */
    private function parseEpisode(string $name): ?array
    {
        foreach (self::EPISODE_PATTERNS as $regex) {
            if (preg_match($regex, $name, $m) === 1) {
                return [(int) $m[1], (int) $m[2]];
            }
        }
        return null;
    }

    private function allocateId(string $candidate, string $newPath): string
    {
        $existing = $this->storage->get($candidate);
        if ($existing === null) {
            return $candidate;
        }
        if (($existing['file_path'] ?? '') === $newPath) {
            return $candidate;
        }

        for ($n = 2; $n <= 99; $n++) {
            $next = sprintf('%s-%d', $candidate, $n);
            $existing = $this->storage->get($next);
            if ($existing === null) {
                return $next;
            }
            if (($existing['file_path'] ?? '') === $newPath) {
                return $next;
            }
        }
        throw new RuntimeException('Could not allocate a free id for ' . $candidate);
    }

    private function readJsonBody(): ?array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function emitJsonHeaders(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
    }

    private function respond(int $status, array $payload): void
    {
        http_response_code($status);
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );
    }
}
