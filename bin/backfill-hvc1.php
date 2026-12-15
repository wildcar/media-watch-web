#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

// Re-tag HEVC share files written before the remux worker forced `hvc1`
// (see MediaWatchStorage::shareVideoTag). Streams are copied as they are:
// no re-encode, and the original media file is never opened for writing.
// Run as the user that owns the share directory (www-data in prod).
//
//   php bin/backfill-hvc1.php --dry-run   # list what would change
//   php bin/backfill-hvc1.php             # re-tag

$dryRun = in_array('--dry-run', $argv, true);
$storage = app_storage();

$done = 0;
$skipped = 0;
$failed = 0;
foreach ($storage->listAllForRemuxAudit() as $row) {
    $id = $row['id'];
    $sharePath = $row['share_path'];
    if ($row['remux_status'] !== 'ready' || $sharePath === '' || !is_file($sharePath)) {
        $skipped++;
        continue;
    }

    $before = $storage->probeVideoTag($sharePath);
    $want = $storage->shareVideoTag($before['codec']);
    if ($want === '' || $before['tag'] === $want) {
        $skipped++;
        continue;
    }

    $size = (int) filesize($sharePath);
    if ($dryRun) {
        fwrite(STDOUT, sprintf("would %s  %s -> %s  %.1f GiB\n", $id, $before['tag'], $want, $size / 1073741824));
        $done++;
        continue;
    }

    // Same advisory lock as the remux worker, so the two never write the
    // same share file at once.
    $lockFile = $sharePath . '.lock';
    $lock = @fopen($lockFile, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock !== false) {
            fclose($lock);
        }
        fwrite(STDERR, sprintf("fail %s  (share file is locked)\n", $id));
        $failed++;
        continue;
    }

    $tmpPath = $sharePath . '.retag.tmp';
    @unlink($tmpPath);
    $cmd = sprintf(
        'ffmpeg -nostdin -y -i %s -map 0:v:0 -map 0:a -c copy -tag:v %s '
        . '-movflags +faststart -f mp4 %s 2>&1',
        escapeshellarg($sharePath),
        escapeshellarg($want),
        escapeshellarg($tmpPath)
    );
    $output = [];
    $rc = 0;
    $started = microtime(true);
    exec($cmd, $output, $rc);

    // A stream copy keeps the size within a fraction of a percent; a much
    // smaller file means ffmpeg stopped early, so the old file stays.
    $after = $rc === 0 && is_file($tmpPath) ? $storage->probeVideoTag($tmpPath) : ['codec' => '', 'tag' => ''];
    $newSize = is_file($tmpPath) ? (int) filesize($tmpPath) : 0;
    $error = match (true) {
        $rc !== 0 => sprintf('ffmpeg rc=%d: %s', $rc, implode(' | ', array_slice($output, -3))),
        $after['tag'] !== $want => sprintf('tag is "%s" after re-tagging', $after['tag']),
        $newSize < $size * 0.98 => sprintf('new file is %d bytes, old one %d', $newSize, $size),
        !@rename($tmpPath, $sharePath) => 'rename tmp -> final failed',
        default => '',
    };

    if ($error === '') {
        fwrite(STDOUT, sprintf(
            "ok   %s  %s -> %s  %.1f GiB  %ds\n",
            $id, $before['tag'], $want, $newSize / 1073741824, (int) round(microtime(true) - $started)
        ));
        $done++;
    } else {
        @unlink($tmpPath);
        fwrite(STDERR, sprintf("fail %s  (%s)\n", $id, $error));
        $failed++;
    }

    flock($lock, LOCK_UN);
    fclose($lock);
    @unlink($lockFile);
}

fwrite(STDOUT, sprintf(
    "\nDone: %d %s, %d failed, %d skipped (not ready, not HEVC, or already tagged)\n",
    $done, $dryRun ? 'to re-tag' : 're-tagged', $failed, $skipped
));
exit($failed === 0 ? 0 : 1);
