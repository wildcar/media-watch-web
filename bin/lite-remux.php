#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Fast copies: for sources whose video is already light, copy the video
 * stream into `<name>.lite.mp4` and re-encode the audio to stereo AAC.
 *
 * Started detached at registration and, as a safety net, by
 * bin/lite-local.php every minute. One runner works at a time and takes
 * the pending fast copies one after another, so registering a whole
 * season does not start a dozen ffmpeg processes on one disk.
 *
 *   php bin/lite-remux.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$queue = app_lite();
$lockPath = dirname((string) app_config()['db_path']) . '/lite-remux.lock';
$ffmpeg = (string) app_config()['ffmpeg_bin'];

while (true) {
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        // Another runner is at work. It looks for new jobs again after
        // releasing the lock, so this one is not needed.
        exit(0);
    }

    while (($job = $queue->claimRemux()) !== null) {
        $jobId = (string) $job['job_id'];
        @unlink($job['output']);
        $result = MediaWatchLiteRunner::run(
            array_merge([$ffmpeg], MediaWatchLiteRunner::fill($job['argv'], $job['source'], $job['output'])),
            (float) $job['duration_seconds'],
            static fn(float $percent, float $fps): bool => $queue->heartbeat($jobId, $percent, $fps),
            5
        );
        if ($result['aborted']) {
            // The record was deleted or registered again meanwhile.
            @unlink($job['output']);
            continue;
        }
        if ($result['rc'] !== 0) {
            $queue->fail($jobId, sprintf('ffmpeg rc=%d: %s', $result['rc'], $result['stderr']));
            continue;
        }
        // A copy that does not check out is queued for a full encode by
        // complete() itself.
        $queue->complete($jobId);
    }

    flock($lock, LOCK_UN);
    fclose($lock);
    // A job registered while the lock was held found it taken and left.
    if (!$queue->hasPendingRemux()) {
        exit(0);
    }
}
