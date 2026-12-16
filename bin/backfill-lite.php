#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Bring records registered before lite copies (or while they were off)
 * into the lite queue: decide for each what it needs, make the fast
 * copies right here one after another, and queue the full encodes behind
 * everything newly downloaded.
 *
 * Run as the user that owns the media folders' lite copies (www-data in
 * prod). Originals are only read.
 *
 *   php bin/backfill-lite.php --dry-run        # show what each record needs
 *   php bin/backfill-lite.php                  # do it
 *   php bin/backfill-lite.php --retry-failed   # also give failed ones another go
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$dryRun = in_array('--dry-run', $argv, true);
$retryFailed = in_array('--retry-failed', $argv, true);
$queue = app_lite();
$storage = app_storage();

if (!$queue->enabled() && !$dryRun) {
    fwrite(STDERR, "Lite copies are off (lite_enabled). Turn them on first, or use --dry-run.\n");
    exit(2);
}

$counts = ['not_needed' => 0, 'remux' => 0, 'encode' => 0, 'ready' => 0, 'failed' => 0];
$seconds = ['remux' => 0.0, 'encode' => 0.0];
$bytes = ['remux' => 0, 'encode' => 0];
$rows = $queue->listForBackfill($retryFailed);

foreach ($rows as $record) {
    $id = (string) $record['id'];
    $source = (string) $record['file_path'];
    if (!is_file($source)) {
        fwrite(STDOUT, sprintf("%-28s source is missing, left to the sweep\n", $id));
        continue;
    }
    if ($dryRun) {
        $probe = $queue->profile()->probe($source);
        $decision = $queue->profile()->classify($probe);
    } else {
        // Priority 1: behind every new download (priority 0).
        $decision = $queue->evaluate($id, $record, 1, true);
        $probe = null;
    }
    $bucket = match (true) {
        $decision['status'] === 'pending' => $decision['mode'],
        default => $decision['status'],
    };
    $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
    if (isset($seconds[$bucket])) {
        $seconds[$bucket] += (float) $record['duration_seconds'];
        $bytes[$bucket] += (int) @filesize($source);
    }
    fwrite(STDOUT, sprintf(
        "%-28s %-10s %s%s\n",
        $id,
        $bucket,
        basename($source),
        $decision['error'] !== '' ? '  (' . $decision['error'] . ')' : ''
    ));
}

fwrite(STDOUT, sprintf(
    "\n%s%d record(s): %d play as they are, %d fast copies (%.1f h, %.1f GiB), "
    . "%d encodes (%.1f h, %.1f GiB), %d already had a copy, %d cannot be converted\n",
    $dryRun ? 'Dry run. ' : '',
    count($rows),
    $counts['not_needed'],
    $counts['remux'], $seconds['remux'] / 3600, $bytes['remux'] / 1024 ** 3,
    $counts['encode'], $seconds['encode'] / 3600, $bytes['encode'] / 1024 ** 3,
    $counts['ready'],
    $counts['failed']
));

if (!$dryRun && $counts['remux'] > 0) {
    fwrite(STDOUT, "Fast copies are being made in the background (bin/lite-remux.php); "
        . "encodes wait in the queue for the worker.\n");
}
