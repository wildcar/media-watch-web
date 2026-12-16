<?php

declare(strict_types=1);

/**
 * Lite copies: the queue.
 *
 * Every record carries its own job state in the `lite_*` columns:
 *
 *   ''           never evaluated (registered before the feature / while off)
 *   not_needed   the original plays as it is
 *   pending      waiting; `lite_mode` says for what: `remux` (fast copy made
 *                by this host) or `encode` (full encode by the worker or,
 *                when the worker is away, by this host)
 *   running      someone holds the job: `lite_job_id`, `lite_worker`,
 *                `lite_lease_until`
 *   ready        `lite_path` exists next to the original
 *   failed       `lite_error` says why
 *
 * One encode runs at a time for the whole system (the media sits on one
 * old disk). Fast copies are not counted. A job is held by a lease that
 * the holder keeps extending; when it stops (the worker PC went to sleep)
 * the job returns to the queue. Each hand-out gets a fresh `lite_job_id`,
 * which also names the temporary file, so a holder that lost its job can
 * never overwrite the next holder's output.
 */
final class MediaWatchLiteQueue
{
    /** Worker names used by this host itself. */
    public const LOCAL_WORKER = 'local';
    public const REMUX_WORKER = 'remux';

    private PDO $pdo;

    /** @param array<string,mixed> $config */
    public function __construct(
        private MediaWatchStorage $storage,
        private MediaWatchLiteProfile $profile,
        private array $config,
    ) {
        $this->pdo = $storage->pdo();
    }

    public function enabled(): bool
    {
        return !empty($this->config['lite_enabled']);
    }

    public function profile(): MediaWatchLiteProfile
    {
        return $this->profile;
    }

    public function leaseSeconds(): int
    {
        return max(5, (int) $this->config['lite_lease_seconds']);
    }

    // ------------------------------------------------------------------
    // Registration
    // ------------------------------------------------------------------

    /**
     * Decide what a record needs and store it. Called right after the
     * record row was written.
     *
     * Registering the same unchanged file again keeps the state it has:
     * a finished copy is not thrown away and a queued job keeps its place.
     * The source counts as changed when its size or modification time
     * differ (the release was updated) — then the old copy is deleted
     * and the job starts over.
     *
     * @param ?array<string,mixed> $before the row as it was before this registration
     * @param string $queuedAt queue timestamp shared by one registration batch
     * @return array{status:string,mode:string,error:string}
     */
    public function evaluate(
        string $id,
        ?array $before,
        int $priority = 0,
        bool $force = false,
        string $queuedAt = '',
    ): array {
        $record = $this->storage->get($id);
        if ($record === null) {
            throw new RuntimeException('No such record: ' . $id);
        }
        $source = (string) $record['file_path'];
        clearstatcache(true, $source);
        $size = (int) @filesize($source);
        $mtime = (int) @filemtime($source);

        $unchanged = $before !== null
            && $before['file_path'] === $source
            && $before['lite_status'] !== ''
            && $before['source_size'] === $size
            && $before['source_mtime'] === $mtime;
        $copyGone = $before !== null && $before['lite_status'] === 'ready' && !is_file((string) $before['lite_path']);
        if ($unchanged && !$copyGone && !$force) {
            return [
                'status' => (string) $before['lite_status'],
                'mode' => (string) $before['lite_mode'],
                'error' => (string) $before['lite_error'],
            ];
        }

        if ($before !== null) {
            $this->dropStale($before, $source, $unchanged);
        }

        $probe = $this->profile->probe($source);
        $decision = $this->profile->classify($probe);
        $litePath = MediaWatchLiteProfile::litePathFor($source);

        if ($decision['status'] === 'pending') {
            if (is_file($litePath)) {
                // A copy is already there: the folder was moved to another
                // library, or the registry was wiped. Take it when it
                // checks out against this source, drop it otherwise.
                if (@filemtime($litePath) >= $mtime && $this->profile->verify($probe, $litePath) === '') {
                    $decision['status'] = 'ready';
                } else {
                    @unlink($litePath);
                }
            }
            if ($decision['status'] === 'pending' && !is_writable(dirname($litePath))) {
                $decision = [
                    'status' => 'failed',
                    'mode' => $decision['mode'],
                    'error' => 'not_writable: the web user cannot write to ' . dirname($litePath),
                ];
            }
        } elseif (is_file($litePath)) {
            @unlink($litePath);
        }

        $stmt = $this->pdo->prepare(
            'UPDATE records SET
                lite_status = :status, lite_mode = :mode, lite_path = :path, lite_error = :error,
                lite_priority = :priority, lite_queued_at = :queued, lite_attempts = 0,
                lite_job_id = "", lite_worker = "", lite_lease_until = 0, lite_started_at = 0,
                lite_percent = 0, lite_fps = 0,
                source_size = :size, source_mtime = :mtime
              WHERE id = :id'
        );
        $stmt->execute([
            ':status' => $decision['status'],
            ':mode' => $decision['mode'],
            ':path' => in_array($decision['status'], ['pending', 'ready'], true) ? $litePath : '',
            ':error' => $decision['error'],
            ':priority' => $priority,
            // One registration call passes one timestamp for all its
            // files, so the episodes of a season queue up in id order.
            ':queued' => $queuedAt !== '' ? $queuedAt : gmdate('Y-m-d\TH:i:s\Z'),
            ':size' => $size,
            ':mtime' => $mtime,
            ':id' => $id,
        ]);

        if ($decision['status'] === 'ready') {
            $this->dropShare($id);
        } elseif ($decision['status'] === 'pending' && $decision['mode'] === 'remux') {
            $this->spawnRemuxRunner();
        }
        return $decision;
    }

    /**
     * Lite copies are off and a record is being registered again. Nothing
     * new is decided, but a copy made from a file that has since changed
     * or moved must not keep playing: it is deleted and the record goes
     * back to "never evaluated".
     *
     * @param array<string,mixed> $before the row as it was before this registration
     */
    public function forgetIfSourceChanged(array $before, string $source): void
    {
        if ($before['lite_status'] === '') {
            return;
        }
        clearstatcache(true, $source);
        $same = $before['file_path'] === $source
            && $before['source_size'] === (int) @filesize($source)
            && $before['source_mtime'] === (int) @filemtime($source);
        if ($same) {
            return;
        }
        $this->dropStale($before, $source, false);
        $this->pdo->prepare(
            'UPDATE records SET lite_status = "", lite_mode = "", lite_path = "", lite_error = "",
                    lite_job_id = "", lite_worker = "", lite_lease_until = 0, lite_percent = 0, lite_fps = 0,
                    source_size = 0, source_mtime = 0
              WHERE id = :id'
        )->execute([':id' => $before['id']]);
    }

    /**
     * Records that were never evaluated, plus — when asked — the failed
     * ones. Used by bin/backfill-lite.php.
     *
     * @return list<array<string,mixed>>
     */
    public function listForBackfill(bool $retryFailed): array
    {
        $sql = 'SELECT * FROM records WHERE lite_status = ""';
        if ($retryFailed) {
            $sql .= ' OR lite_status = "failed"';
        }
        $out = [];
        foreach ($this->pdo->query($sql . ' ORDER BY id') as $row) {
            $out[] = $this->storage->mapRow($row);
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Handing out jobs
    // ------------------------------------------------------------------

    /**
     * Give the next encode job to `$worker`, or null when there is none
     * to give: the feature is off, the disk is nearly full, an encode is
     * already running, or the queue is empty.
     *
     * A remote worker may take over the job this host is encoding itself
     * while it is under half done: the worker starts the file again and
     * still finishes sooner, and the local encoder stops when it sees the
     * job id change.
     *
     * @return ?array{job_id:string,id:string,source:string,output:string,
     *   source_rel:?string,output_rel:?string,argv:list<string>,
     *   duration_seconds:float,lease_seconds:int}
     */
    public function claim(string $worker, bool $remote): ?array
    {
        if (!$this->enabled() || !$this->hasFreeSpace()) {
            return null;
        }
        $this->reapExpired();

        // A candidate can turn out unusable (source deleted, no video
        // stream); it is marked failed and the next one is tried.
        for ($guard = 0; $guard < 50; $guard++) {
            $row = $this->takeEncodeJob($worker, $remote);
            if ($row === null) {
                return null;
            }
            $source = (string) $row['file_path'];
            $probe = is_file($source) ? $this->profile->probe($source) : null;
            if ($probe === null || $probe['video'] === null) {
                $this->markFailed((string) $row['id'], 'the source file is missing or has no video stream');
                continue;
            }
            return $this->describeJob($row, $this->profile->encodeArgs($probe), $probe);
        }
        return null;
    }

    /**
     * Next fast-copy job for this host's remux runner.
     *
     * @return ?array<string,mixed> same shape as claim()
     */
    public function claimRemux(): ?array
    {
        if (!$this->enabled() || !$this->hasFreeSpace()) {
            return null;
        }
        for ($guard = 0; $guard < 50; $guard++) {
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $row = $this->pdo->query(
                    'SELECT * FROM records WHERE lite_status = "pending" AND lite_mode = "remux"
                      ORDER BY lite_priority, lite_queued_at, id LIMIT 1'
                )->fetch();
                if (!is_array($row)) {
                    $this->pdo->exec('COMMIT');
                    return null;
                }
                $row = $this->markRunning($row, self::REMUX_WORKER);
                $this->pdo->exec('COMMIT');
            } catch (Throwable $e) {
                $this->pdo->exec('ROLLBACK');
                throw $e;
            }
            $source = (string) $row['file_path'];
            $probe = is_file($source) ? $this->profile->probe($source) : null;
            if ($probe === null || $probe['video'] === null) {
                $this->markFailed((string) $row['id'], 'the source file is missing or has no video stream');
                continue;
            }
            return $this->describeJob($row, $this->profile->remuxArgs($probe), $probe);
        }
        return null;
    }

    /** Extend the lease. False: the job is no longer held under this id. */
    public function heartbeat(string $jobId, float $percent, float $fps): bool
    {
        if ($jobId === '') {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE records SET lite_lease_until = :lease, lite_percent = :p, lite_fps = :f
              WHERE lite_job_id = :job AND lite_status = "running"'
        );
        $stmt->execute([
            ':lease' => time() + $this->leaseSeconds(),
            ':p' => max(0.0, min(100.0, $percent)),
            ':f' => max(0.0, $fps),
            ':job' => $jobId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * The holder says the output is written. Check it, move it next to
     * the original, mark the record ready.
     *
     * @return array{code:int,id:string,error:string} code 200 ready,
     *   409 the job is not held under this id, 422 the output was refused
     */
    public function complete(string $jobId): array
    {
        $row = $this->findRunning($jobId);
        if ($row === null) {
            return ['code' => 409, 'id' => '', 'error' => 'the job is not held under this id'];
        }
        // Checking a large file can take a while; keep the job ours.
        $this->heartbeat($jobId, (float) $row['lite_percent'], (float) $row['lite_fps']);

        $id = (string) $row['id'];
        $tmp = $this->tmpPath($jobId);
        $source = (string) $row['file_path'];
        $error = is_file($source)
            ? $this->finalize($row, $tmp, $this->profile->probe($source))
            : 'the source file is gone';
        if ($error !== '') {
            @unlink($tmp);
            if ($row['lite_mode'] === 'remux') {
                // A fast copy that does not check out is worth one full
                // encode before giving up.
                $this->requeue($id, 'encode', 0, 'fast copy was refused: ' . $error);
            } else {
                $this->markFailed($id, 'the finished copy was refused: ' . $error);
            }
            return ['code' => 422, 'id' => $id, 'error' => $error];
        }
        return ['code' => 200, 'id' => $id, 'error' => ''];
    }

    /**
     * The holder gave up on the job. It goes back to the queue until it
     * has failed `lite_max_attempts` times. A fast copy that fails is
     * queued for a full encode instead: what a stream copy cannot carry,
     * an encode usually can.
     *
     * @return bool false when the job is not held under this id
     */
    public function fail(string $jobId, string $error): bool
    {
        $row = $this->findRunning($jobId);
        if ($row === null) {
            return false;
        }
        @unlink($this->tmpPath($jobId));
        $id = (string) $row['id'];
        $error = MediaWatchLiteProfile::clip(trim($error) !== '' ? trim($error) : 'the worker reported a failure', 2000);

        if ($row['lite_mode'] === 'remux') {
            $this->requeue($id, 'encode', 0, 'fast copy failed: ' . $error);
            return true;
        }
        $attempts = (int) $row['lite_attempts'] + 1;
        if ($attempts >= max(1, (int) $this->config['lite_max_attempts'])) {
            $this->markFailed($id, $error, $attempts);
        } else {
            $this->requeue($id, 'encode', $attempts, $error);
        }
        return true;
    }

    /**
     * Verify a finished temporary file and move it into place.
     * Returns '' on success, otherwise the reason.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $sourceProbe
     */
    public function finalize(array $row, string $tmp, array $sourceProbe): string
    {
        $error = $this->profile->verify($sourceProbe, $tmp);
        if ($error !== '') {
            return $error;
        }
        $target = (string) $row['lite_path'];
        if ($target === '') {
            return 'the record has no lite path';
        }
        @chmod($tmp, 0664);
        if (!@rename($tmp, $target)) {
            return 'cannot move the copy to ' . $target;
        }
        $this->pdo->prepare(
            'UPDATE records SET lite_status = "ready", lite_error = "", lite_job_id = "", lite_worker = "",
                    lite_lease_until = 0, lite_percent = 100, lite_fps = 0, updated_at = :u
              WHERE id = :id'
        )->execute([':u' => gmdate('c'), ':id' => (string) $row['id']]);
        $this->dropShare((string) $row['id']);
        return '';
    }

    /**
     * Return jobs whose holder went silent to the queue and delete what
     * they had written. Returns how many jobs were returned.
     */
    public function reapExpired(): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, lite_job_id FROM records WHERE lite_status = "running" AND lite_lease_until < :now'
        );
        $stmt->execute([':now' => time()]);
        $count = 0;
        foreach ($stmt->fetchAll() as $row) {
            $update = $this->pdo->prepare(
                'UPDATE records SET lite_status = "pending", lite_job_id = "", lite_worker = "",
                        lite_lease_until = 0, lite_started_at = 0, lite_percent = 0, lite_fps = 0
                  WHERE id = :id AND lite_job_id = :job AND lite_status = "running" AND lite_lease_until < :now'
            );
            $update->execute([':id' => $row['id'], ':job' => $row['lite_job_id'], ':now' => time()]);
            if ($update->rowCount() > 0) {
                @unlink($this->tmpPath((string) $row['lite_job_id']));
                $count++;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------------
    // State for the pages, the bot and the timer
    // ------------------------------------------------------------------

    /** Note that a remote worker is alive. '' keeps the name it gave before. */
    public function touchWorker(string $name = ''): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO lite_state (key, value) VALUES (:k, :v)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        if ($name !== '') {
            $stmt->execute([':k' => 'worker_name', ':v' => $name]);
        }
        $stmt->execute([':k' => 'worker_seen', ':v' => (string) time()]);
    }

    /** Seconds since a remote worker last asked for anything; null if never. */
    public function workerSeenAgo(): ?int
    {
        $seen = $this->state('worker_seen');
        return $seen === null ? null : max(0, time() - (int) $seen);
    }

    public function hasRunningEncode(): bool
    {
        return $this->pdo->query(
            'SELECT 1 FROM records WHERE lite_status = "running" AND lite_mode = "encode" LIMIT 1'
        )->fetch() !== false;
    }

    public function hasPendingRemux(): bool
    {
        return $this->pdo->query(
            'SELECT 1 FROM records WHERE lite_status = "pending" AND lite_mode = "remux" LIMIT 1'
        )->fetch() !== false;
    }

    /**
     * @param ?list<string> $ids records whose state the caller wants
     * @return array<string,mixed>
     */
    public function status(?array $ids = null): array
    {
        $this->reapExpired();
        $queueLength = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM records WHERE lite_status = "pending" AND lite_mode = "encode"'
        )->fetchColumn();

        $current = null;
        $row = $this->pdo->query(
            'SELECT * FROM records WHERE lite_status = "running" AND lite_mode = "encode" LIMIT 1'
        )->fetch();
        if (is_array($row)) {
            $current = [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'percent' => round((float) $row['lite_percent'], 1),
                'fps' => round((float) $row['lite_fps'], 1),
                'worker' => (string) $row['lite_worker'],
                'eta_seconds' => $this->etaSeconds($row),
            ];
        }

        $worker = null;
        $seen = $this->state('worker_seen');
        if ($seen !== null) {
            $worker = [
                'name' => (string) ($this->state('worker_name') ?? ''),
                'last_seen' => gmdate('c', (int) $seen),
                'seconds_ago' => max(0, time() - (int) $seen),
            ];
        }

        $out = [
            'enabled' => $this->enabled(),
            'queue_length' => $queueLength,
            'current' => $current,
            'worker' => $worker,
        ];
        $records = [];
        if ($ids !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT lite_status, lite_mode, lite_percent, lite_error FROM records WHERE id = :id'
            );
            foreach (array_slice(array_unique($ids), 0, 500) as $id) {
                $stmt->execute([':id' => $id]);
                $r = $stmt->fetch();
                if (is_array($r)) {
                    $records[$id] = [
                        'status' => (string) $r['lite_status'],
                        'mode' => (string) $r['lite_mode'],
                        'percent' => round((float) $r['lite_percent'], 1),
                        'error' => (string) $r['lite_error'],
                        // For people: the bot puts it into its message.
                        'reason' => $r['lite_status'] === 'failed'
                            ? self::failReason((string) $r['lite_error'])['text']
                            : '',
                    ];
                }
            }
        }
        // Always present, and an empty map stays a JSON object, not [].
        $out['records'] = $records === [] ? new stdClass() : $records;
        return $out;
    }

    /**
     * What the watch page shows while a copy is not there yet.
     *
     * @param array<string,mixed> $record
     * @return array{state:string,mode:string,percent:float,eta_seconds:?int,ahead:int}
     *   state: `queued` or `running`; `ahead`: encode jobs in front of this one
     */
    public function progress(array $record): array
    {
        $running = $record['lite_status'] === 'running';
        $ahead = 0;
        if (!$running && $record['lite_mode'] === 'encode') {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM records
                  WHERE lite_mode = "encode" AND id != :id AND (
                        lite_status = "running"
                     OR (lite_status = "pending" AND (
                            lite_priority < :p
                         OR (lite_priority = :p AND lite_queued_at < :q)
                         OR (lite_priority = :p AND lite_queued_at = :q AND id < :id))))'
            );
            $stmt->execute([
                ':id' => $record['id'],
                ':p' => $record['lite_priority'],
                ':q' => $record['lite_queued_at'],
            ]);
            $ahead = (int) $stmt->fetchColumn();
        }
        return [
            'state' => $running ? 'running' : 'queued',
            'mode' => (string) $record['lite_mode'],
            'percent' => $running ? round((float) $record['lite_percent'], 1) : 0.0,
            'eta_seconds' => $running ? $this->etaSeconds($record) : null,
            'ahead' => $ahead,
        ];
    }

    /**
     * Why there is no copy, in words a viewer can use (end-user text, so
     * Russian). The stored error starts with a short code for the known
     * causes; anything else is a technical message, returned as `detail`
     * for a small print line.
     *
     * @return array{text:string,detail:string}
     */
    public static function failReason(string $error): array
    {
        $text = match (true) {
            str_starts_with($error, 'dv5:') =>
                'Файл записан в Dolby Vision без слоя HDR10 (профиль 5). При перекодировании его цвета '
                . 'получаются неверными, поэтому версия для просмотра в браузере не делается.',
            str_starts_with($error, 'no_video:') => 'В файле не нашлось видеодорожки.',
            str_starts_with($error, 'not_writable:') =>
                'Сервер не может записать версию для просмотра в папку с этим файлом.',
            default => 'Подготовить версию для просмотра в браузере не получилось.',
        };
        $known = preg_match('/^(dv5|no_video|not_writable):/', $error) === 1;
        return ['text' => $text, 'detail' => $known ? '' : MediaWatchLiteProfile::clip($error, 300)];
    }

    // ------------------------------------------------------------------
    // Files
    // ------------------------------------------------------------------

    public function tmpDir(): string
    {
        return (string) $this->config['lite_tmp_dir'];
    }

    public function tmpPath(string $jobId): string
    {
        // Job ids are generated here as hex; refuse anything else so a
        // crafted id can never name a file outside the temporary folder.
        if (preg_match('/^[a-f0-9]{8,64}$/', $jobId) !== 1) {
            return $this->tmpDir() . '/invalid-job-id.mp4';
        }
        return $this->tmpDir() . '/' . $jobId . '.mp4';
    }

    /**
     * Delete a removed record's lite copy and any half-written output,
     * then the folders left empty. Returns true when a lite copy was
     * deleted.
     *
     * @param array<string,mixed> $record
     */
    public function removeCopies(array $record): bool
    {
        if ((string) $record['lite_job_id'] !== '') {
            @unlink($this->tmpPath((string) $record['lite_job_id']));
        }
        $litePath = (string) $record['lite_path'];
        if ($litePath === '') {
            $litePath = MediaWatchLiteProfile::litePathFor((string) $record['file_path']);
        }
        if (!MediaWatchLiteProfile::isLiteCopy($litePath) || !is_file($litePath) || !@unlink($litePath)) {
            return false;
        }
        $this->pruneEmptyDirs(dirname($litePath));
        return true;
    }

    /**
     * Lite copies under the media roots that no record points at.
     * `original` tells whether a video with the same name still sits
     * next to the copy.
     *
     * @return list<array{path:string,original:bool}>
     */
    public function findOrphans(): array
    {
        $known = [];
        foreach ($this->pdo->query('SELECT file_path, lite_path FROM records') as $row) {
            $known[(string) $row['lite_path']] = true;
            // A never-evaluated record still owns the copy next to it.
            $known[MediaWatchLiteProfile::litePathFor((string) $row['file_path'])] = true;
        }
        $out = [];
        foreach ($this->storage->mediaRoots() as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $entry) {
                $path = $entry->getPathname();
                if (!$entry->isFile() || !MediaWatchLiteProfile::isLiteCopy($path) || isset($known[$path])) {
                    continue;
                }
                $out[] = ['path' => $path, 'original' => self::hasSibling($path)];
            }
        }
        return $out;
    }

    /**
     * Delete orphan copies whose original is gone too. A copy that was
     * touched within the last hour is left alone: it may belong to a
     * registration that is still in flight. Returns the deleted paths.
     *
     * @return list<string>
     */
    public function sweepOrphans(): array
    {
        $deleted = [];
        foreach ($this->findOrphans() as $orphan) {
            if ($orphan['original'] || @filemtime($orphan['path']) > time() - 3600) {
                continue;
            }
            if (@unlink($orphan['path'])) {
                $deleted[] = $orphan['path'];
                $this->pruneEmptyDirs(dirname($orphan['path']));
            }
        }
        return $deleted;
    }

    /**
     * Delete temporary files no running job owns once they have not been
     * written to for a full lease. Returns how many were deleted.
     */
    public function cleanupTmp(): int
    {
        $dir = $this->tmpDir();
        if (!is_dir($dir)) {
            return 0;
        }
        $held = [];
        foreach ($this->pdo->query('SELECT lite_job_id FROM records WHERE lite_status = "running"') as $row) {
            $held[(string) $row['lite_job_id']] = true;
        }
        $count = 0;
        foreach (glob($dir . '/*.mp4') ?: [] as $file) {
            clearstatcache(true, $file);
            if (isset($held[basename($file, '.mp4')]) || @filemtime($file) > time() - $this->leaseSeconds()) {
                continue;
            }
            if (@unlink($file)) {
                $count++;
            }
        }
        return $count;
    }

    /** Start bin/lite-remux.php detached; a second runner exits at once. */
    public function spawnRemuxRunner(): void
    {
        $runner = dirname(__DIR__) . '/bin/lite-remux.php';
        $php = getenv('MEDIA_WATCH_PHP_CLI') ?: '/usr/bin/php';
        @exec(sprintf('nohup %s %s > /dev/null 2>&1 &', escapeshellarg($php), escapeshellarg($runner)));
    }

    /** Path relative to the worker's share, or null when outside it. */
    public function relativePath(string $path): ?string
    {
        $base = (string) $this->config['media_base'];
        if ($base === '' || !str_starts_with($path, $base . '/')) {
            return null;
        }
        return substr($path, strlen($base) + 1);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @return ?array<string,mixed> the row now marked running
     */
    private function takeEncodeJob(string $worker, bool $remote): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $picked = null;
            $running = $this->pdo->query(
                'SELECT * FROM records WHERE lite_status = "running" AND lite_mode = "encode" LIMIT 1'
            )->fetch();
            if (is_array($running)) {
                $takeover = $remote
                    && $running['lite_worker'] === self::LOCAL_WORKER
                    && (float) $running['lite_percent'] < 50.0
                    && $this->relativePath((string) $running['file_path']) !== null;
                if ($takeover) {
                    $picked = $running;
                }
            } else {
                $rows = $this->pdo->query(
                    'SELECT * FROM records WHERE lite_status = "pending" AND lite_mode = "encode"
                      ORDER BY lite_priority, lite_queued_at, id'
                );
                foreach ($rows as $row) {
                    // A file outside the share cannot be reached by a
                    // remote worker; it waits for this host's encoder.
                    if ($remote && $this->relativePath((string) $row['file_path']) === null) {
                        continue;
                    }
                    $picked = $row;
                    break;
                }
            }
            if ($picked !== null) {
                $picked = $this->markRunning($picked, $worker);
            }
            $this->pdo->exec('COMMIT');
            return $picked;
        } catch (Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function markRunning(array $row, string $worker): array
    {
        $jobId = bin2hex(random_bytes(8));
        $now = time();
        $this->pdo->prepare(
            'UPDATE records SET lite_status = "running", lite_job_id = :job, lite_worker = :worker,
                    lite_lease_until = :lease, lite_started_at = :now, lite_percent = 0, lite_fps = 0
              WHERE id = :id'
        )->execute([
            ':job' => $jobId,
            ':worker' => $worker,
            ':lease' => $now + $this->leaseSeconds(),
            ':now' => $now,
            ':id' => $row['id'],
        ]);
        $row['lite_job_id'] = $jobId;
        $row['lite_worker'] = $worker;
        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $argv
     * @param array<string,mixed> $probe
     * @return array<string,mixed>
     */
    private function describeJob(array $row, array $argv, array $probe): array
    {
        $dir = $this->tmpDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $output = $this->tmpPath((string) $row['lite_job_id']);
        return [
            'job_id' => (string) $row['lite_job_id'],
            'id' => (string) $row['id'],
            'source' => (string) $row['file_path'],
            'output' => $output,
            'source_rel' => $this->relativePath((string) $row['file_path']),
            'output_rel' => $this->relativePath($output),
            'argv' => $argv,
            'duration_seconds' => round((float) $probe['duration'], 3),
            'lease_seconds' => $this->leaseSeconds(),
        ];
    }

    /** @return ?array<string,mixed> */
    private function findRunning(string $jobId): ?array
    {
        if ($jobId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM records WHERE lite_job_id = :job AND lite_status = "running" LIMIT 1'
        );
        $stmt->execute([':job' => $jobId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function markFailed(string $id, string $error, ?int $attempts = null): void
    {
        $this->pdo->prepare(
            'UPDATE records SET lite_status = "failed", lite_error = :e, lite_job_id = "", lite_worker = "",
                    lite_lease_until = 0, lite_percent = 0, lite_fps = 0,
                    lite_attempts = COALESCE(:a, lite_attempts), updated_at = :u
              WHERE id = :id'
        )->execute([':e' => $error, ':a' => $attempts, ':u' => gmdate('c'), ':id' => $id]);
    }

    private function requeue(string $id, string $mode, int $attempts, string $error): void
    {
        $this->pdo->prepare(
            'UPDATE records SET lite_status = "pending", lite_mode = :m, lite_error = :e, lite_attempts = :a,
                    lite_job_id = "", lite_worker = "", lite_lease_until = 0, lite_started_at = 0,
                    lite_percent = 0, lite_fps = 0
              WHERE id = :id'
        )->execute([':m' => $mode, ':e' => $error, ':a' => $attempts, ':id' => $id]);
    }

    /**
     * Before a record is evaluated afresh: stop what was running for it
     * and delete the copy made from the previous source.
     *
     * @param array<string,mixed> $before
     */
    private function dropStale(array $before, string $newSource, bool $unchanged): void
    {
        if ((string) $before['lite_job_id'] !== '') {
            // The holder's next heartbeat gets "job lost" and it stops.
            @unlink($this->tmpPath((string) $before['lite_job_id']));
        }
        if ($unchanged) {
            return;
        }
        $oldLite = (string) $before['lite_path'];
        $oldSource = (string) $before['file_path'];
        if ($oldLite !== '' && is_file($oldLite) && ($oldSource === $newSource || !is_file($oldSource))) {
            @unlink($oldLite);
        }
        // A share file was cut from the previous source as well. Rows
        // from before lite copies carry no size (0): those are kept.
        $knewSource = (int) $before['source_size'] > 0 || $oldSource !== $newSource;
        $share = (string) $before['share_path'];
        if ($knewSource && $share !== '' && is_file($share)) {
            @unlink($share);
            $this->pdo->prepare('UPDATE records SET share_path = "", remux_status = "" WHERE id = :id')
                ->execute([':id' => $before['id']]);
        }
    }

    /** The lite copy replaces the file the old remux worker put in Share/. */
    private function dropShare(string $id): void
    {
        $stmt = $this->pdo->prepare('SELECT share_path FROM records WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $share = (string) ($stmt->fetchColumn() ?: '');
        if ($share === '') {
            return;
        }
        if (is_file($share)) {
            @unlink($share);
        }
        @unlink($share . '.lock');
        $this->pdo->prepare('UPDATE records SET share_path = "", remux_status = "", remux_error = "" WHERE id = :id')
            ->execute([':id' => $id]);
    }

    /** Remove `$dir` and its parents while empty, never a media root. */
    private function pruneEmptyDirs(string $dir): void
    {
        $roots = $this->storage->mediaRoots();
        for ($depth = 0; $depth < 8; $depth++) {
            $insideRoot = false;
            foreach ($roots as $root) {
                if (str_starts_with($dir, rtrim($root, '/') . '/')) {
                    $insideRoot = true;
                    break;
                }
            }
            // rmdir() refuses a folder that still has anything in it.
            if (!$insideRoot || !@rmdir($dir)) {
                return;
            }
            $dir = dirname($dir);
        }
    }

    private function hasFreeSpace(): bool
    {
        $need = (int) $this->config['lite_min_free_gb'];
        if ($need <= 0) {
            return true;
        }
        $dir = $this->tmpDir();
        while ($dir !== '/' && $dir !== '.' && !is_dir($dir)) {
            $dir = dirname($dir);
        }
        $free = @disk_free_space($dir);
        return $free === false || $free >= $need * 1024 ** 3;
    }

    /** @param array<string,mixed> $row */
    private function etaSeconds(array $row): ?int
    {
        $percent = (float) $row['lite_percent'];
        $started = (int) $row['lite_started_at'];
        if ($percent < 1.0 || $started <= 0) {
            return null;
        }
        $elapsed = max(1, time() - $started);
        return (int) round($elapsed * (100.0 - $percent) / $percent);
    }

    private function state(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM lite_state WHERE key = :k');
        $stmt->execute([':k' => $key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /** Is there another file with the same name stem next to this lite copy? */
    private static function hasSibling(string $litePath): bool
    {
        $prefix = substr(basename($litePath), 0, -strlen(MediaWatchLiteProfile::SUFFIX)) . '.';
        foreach (@scandir(dirname($litePath)) ?: [] as $name) {
            if (str_starts_with($name, $prefix) && !MediaWatchLiteProfile::isLiteCopy($name)) {
                return true;
            }
        }
        return false;
    }
}
