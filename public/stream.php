<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$id = request_id();
if ($id === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Missing id';
    exit;
}

$record = app_storage()->get($id);
if ($record === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found';
    exit;
}

$wantShare = isset($_GET['share']) && $_GET['share'] !== '' && $_GET['share'] !== '0';
$asAttachment = isset($_GET['download']) && $_GET['download'] !== '' && $_GET['download'] !== '0';

if ($wantShare) {
    // `?share=1` is the address of "the copy that plays in a browser".
    // It went out in links and Telegram previews when that copy lived in
    // Share/, so it stays and now serves the lite copy first.
    $playback = app_storage()->playback($record);
    if (!in_array($playback['mode'], ['lite', 'share', 'original'], true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Share file is not ready';
        exit;
    }
    $filePath = $playback['path'];
    $mimeType = $playback['mime'];
} else {
    $filePath = (string) ($record['file_path'] ?? '');
    $mimeType = trim((string) ($record['mime_type'] ?? ''));
}

if ($filePath === '' || !is_file($filePath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'File is missing';
    exit;
}

MediaWatchStreamer::send(
    $filePath,
    $mimeType,
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    $asAttachment,
    !empty(app_config()['use_xsendfile']),
);
