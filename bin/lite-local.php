#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Minute tick of the lite queue on the media host (systemd timer in
 * deploy/). Does the housekeeping, then — when no worker has asked for a
 * job for `lite_local_idle_seconds` and nothing is being encoded — takes
 * one encode job and runs it here at the lowest CPU and disk priority.
 *
 * An encode takes hours on this host; the timer simply does not start a
 * second run while one is active.
 *
 *   php bin/lite-local.php            # one tick
 *   php bin/lite-local.php --quiet    # for the timer: log only what happened
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$quiet = in_array('--quiet', $argv, true);
$config = app_config();
$queue = app_lite();
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        fwrite(STDERR, $line . "\n");
    }
};

// Housekeeping runs even with the feature off, so switching it off never
// leaves a half-written file or a stuck job behind.
$reaped = $queue->reapExpired();
$cleaned = $queue->cleanupTmp();
if ($reaped > 0 || $cleaned > 0) {
    fwrite(STDERR, sprintf("lite: %d job(s) returned to the queue, %d temporary file(s) removed\n", $reaped, $cleaned));
}
if (!$queue->enabled()) {
    $say('lite: disabled');
    exit(0);
}
if ($queue->hasPendingRemux()) {
    $queue->spawnRemuxRunner();
}
if (empty($config['lite_local_enabled'])) {
    $say('lite: local encoding is off');
    exit(0);
}

$idle = (int) $config['lite_local_idle_seconds'];
$seenAgo = $queue->workerSeenAgo();
if ($seenAgo !== null && $seenAgo < $idle) {
    $say(sprintf('lite: the worker asked %d s ago, leaving the queue to it', $seenAgo));
    exit(0);
}

$job = $queue->claim(MediaWatchLiteQueue::LOCAL_WORKER, false);
if ($job === null) {
    $say('lite: nothing to encode');
    exit(0);
}

$jobId = (string) $job['job_id'];
fwrite(STDERR, sprintf("lite: encoding %s here (job %s)\n", $job['id'], $jobId));
@unlink($job['output']);
$command = array_merge(
    MediaWatchLiteRunner::lowPriorityPrefix(),
    [(string) $config['ffmpeg_bin']],
    MediaWatchLiteRunner::fill($job['argv'], $job['source'], $job['output'])
);
$result = MediaWatchLiteRunner::run(
    $command,
    (float) $job['duration_seconds'],
    // False once the job id changed: the worker came back and took the
    // job over, or the record was deleted.
    static fn(float $percent, float $fps): bool => $queue->heartbeat($jobId, $percent, $fps),
    max(1, min(10, intdiv($queue->leaseSeconds(), 3)))
);

if ($result['aborted']) {
    @unlink($job['output']);
    fwrite(STDERR, sprintf("lite: %s was taken away, stopped\n", $job['id']));
    exit(0);
}
if ($result['rc'] !== 0) {
    $queue->fail($jobId, sprintf('ffmpeg rc=%d: %s', $result['rc'], $result['stderr']));
    fwrite(STDERR, sprintf("lite: %s failed: rc=%d %s\n", $job['id'], $result['rc'], $result['stderr']));
    exit(1);
}
$done = $queue->complete($jobId);
if ($done['code'] === 409) {
    @unlink($job['output']);
}
fwrite(STDERR, sprintf(
    "lite: %s %s\n",
    $job['id'],
    $done['code'] === 200 ? 'is ready' : 'was not accepted: ' . $done['error']
));
exit($done['code'] === 200 ? 0 : 1);
