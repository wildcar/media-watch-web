#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Drop database rows whose `file_path` no longer exists on disk.
 *
 * Files are routinely deleted (rutracker re-uploads supersede the old
 * release; user manually clears Plex; storage hits the cap). The DB
 * row stays around forever though, so /watch/<id> 404s and /list
 * surfaces dead links. Run this periodically (systemd timer is set up
 * in deploy/) to keep the catalogue honest. The lite copy that sat next
 * to a vanished original goes with it, and so do lite copies left
 * without both a record and an original.
 *
 *   php bin/sweep-missing.php
 *   php bin/sweep-missing.php --quiet   # for the timer; only error logs
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$opts = getopt('', ['quiet']);
$quiet = isset($opts['quiet']);

$deleted = app_storage()->sweepMissing();
$count = count($deleted);

if (!$quiet || $count > 0) {
    fwrite(STDERR, "swept $count missing record(s)\n");
    foreach ($deleted as $id) {
        fwrite(STDERR, "  - $id\n");
    }
}

// Lite copies no record points at. One whose original is gone as well is
// deleted; one that still sits next to its original is only reported
// (the record was removed on purpose, the files were kept).
$lite = app_lite();
$removed = $lite->sweepOrphans();
$kept = $lite->findOrphans();
if (!$quiet || $removed !== []) {
    fwrite(STDERR, sprintf("removed %d orphan lite copy(ies)\n", count($removed)));
    foreach ($removed as $path) {
        fwrite(STDERR, "  - $path\n");
    }
}
if (!$quiet && $kept !== []) {
    fwrite(STDERR, sprintf("%d lite copy(ies) without a record were left in place:\n", count($kept)));
    foreach ($kept as $orphan) {
        fwrite(STDERR, "  - {$orphan['path']}\n");
    }
}
