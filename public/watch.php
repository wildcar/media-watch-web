<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: text/html; charset=UTF-8');

$id = request_id();
if ($id === '') {
    http_response_code(400);
    echo 'Missing id';
    exit;
}

$record = app_storage()->get($id);
if ($record === null) {
    http_response_code(404);
    echo 'Not found';
    exit;
}

$title = trim((string) ($record['title'] ?? 'Видео'));
$description = trim((string) ($record['description'] ?? ''));
$ogDescription = $description !== '' ? $description : 'Просмотр видео в браузере';

$posterUrl = trim((string) ($record['poster_url'] ?? ''));
$mimeType = trim((string) ($record['mime_type'] ?? ''));
$videoWidth = (int) ($record['video_width'] ?? 0);
$videoHeight = (int) ($record['video_height'] ?? 0);
$watchUrl = full_url('/watch/' . rawurlencode($id));
$originalStreamUrl = full_url('/stream/' . rawurlencode($id));
$shareStreamUrl = full_url('/stream/' . rawurlencode($id) . '?share=1');
$downloadUrl = $originalStreamUrl . '?download=1';
$filename = trim(basename((string) ($record['file_path'] ?? '')));
$ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
$siteName = (string) app_config()['site_name'];

// What to render in place of the player. The choice of the source file
// is shared with stream.php (MediaWatchStorage::playback):
//   `lite` / `share` / `original` → <video> with that file;
//   `pending`    → a copy is queued or being made: progress + auto-refresh;
//   `failed`     → no copy could be made: the reason + download link;
//   `unplayable` → "Воспроизведение здесь невозможно".
$playback = app_storage()->playback($record);
$playerMode = $playback['mode'];
$isPlayable = in_array($playerMode, ['lite', 'share', 'original'], true);
$playerSrc = match ($playerMode) {
    'lite', 'share' => $shareStreamUrl,
    'original' => $originalStreamUrl,
    default => '',
};
$playerMime = $playback['mime'];

$liteStatus = (string) ($record['lite_status'] ?? '');
$liteMode = (string) ($record['lite_mode'] ?? '');

// While waiting: where the job stands. `null` for a record that still
// waits for the old remux worker (registered with lite copies off).
$progress = $playerMode === 'pending' && in_array($liteStatus, ['pending', 'running'], true)
    ? app_lite()->progress($record)
    : null;

// Why there is no copy, in words a viewer can use, plus the technical
// message as a small detail line when the cause is not a known one.
$failReason = '';
$failDetail = '';
if ($playerMode === 'failed') {
    $reason = MediaWatchLiteQueue::failReason((string) ($record['lite_error'] ?? ''));
    $failReason = $reason['text'];
    $failDetail = $reason['detail'];
}

// The lite copy of an encoded source is smaller than the original; the
// preview must be told the size of what it will actually get.
if ($playerMode === 'lite' && $liteMode === 'encode' && $videoWidth > 0 && $videoHeight > 0) {
    [$videoWidth, $videoHeight] = app_lite()->profile()->targetSize($videoWidth, $videoHeight);
}

// Downloads: the lite copy when there is one, and always the original.
$originalPath = (string) ($record['file_path'] ?? '');
$originalSize = is_file($originalPath) ? (int) filesize($originalPath) : 0;
$liteSize = $playerMode === 'lite' ? (int) filesize($playback['path']) : 0;
$liteDownloadUrl = $shareStreamUrl . '&download=1';
$liteFilename = $playerMode === 'lite' ? basename($playback['path']) : '';
// The usual name of the copy's frame size, by its long side. A fast copy
// keeps the size of its source, so it is not always 1080p.
$liteLong = max($videoWidth, $videoHeight);
$liteQuality = match (true) {
    $liteLong >= 1900 => '1080p',
    $liteLong >= 1260 => '720p',
    $liteLong >= 840 => '480p',
    default => '',
};

// og:video should point at whatever is actually playable, so Telegram
// can build an inline preview. If nothing is playable yet, drop the
// video tags entirely — clients will render a plain article card.
$ogVideoUrl = $isPlayable ? $playerSrc : '';
$ogVideoType = $isPlayable ? $playerMime : '';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · <?= e($siteName) ?></title>
    <meta name="description" content="<?= e($ogDescription) ?>">
    <meta name="robots" content="noindex">
<?php if ($playerMode === 'pending'): ?>
    <meta http-equiv="refresh" content="30">
<?php endif; ?>

    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e($ogDescription) ?>">
    <meta property="og:type" content="video.movie">
    <meta property="og:url" content="<?= e($watchUrl) ?>">
<?php if ($posterUrl !== ''): ?>
    <meta property="og:image" content="<?= e($posterUrl) ?>">
<?php endif; ?>

<?php if ($ogVideoUrl !== ''): ?>
    <meta property="og:video" content="<?= e($ogVideoUrl) ?>">
    <meta property="og:video:url" content="<?= e($ogVideoUrl) ?>">
    <meta property="og:video:secure_url" content="<?= e($ogVideoUrl) ?>">
<?php if ($ogVideoType !== ''): ?>
    <meta property="og:video:type" content="<?= e($ogVideoType) ?>">
<?php endif; ?>
<?php if ($videoWidth > 0 && $videoHeight > 0): ?>
    <meta property="og:video:width" content="<?= $videoWidth ?>">
    <meta property="og:video:height" content="<?= $videoHeight ?>">
<?php endif; ?>

    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:player" content="<?= e($ogVideoUrl) ?>">
    <meta name="twitter:player:stream" content="<?= e($ogVideoUrl) ?>">
<?php if ($ogVideoType !== ''): ?>
    <meta name="twitter:player:stream:content_type" content="<?= e($ogVideoType) ?>">
<?php endif; ?>
<?php if ($videoWidth > 0 && $videoHeight > 0): ?>
    <meta name="twitter:player:width" content="<?= $videoWidth ?>">
    <meta name="twitter:player:height" content="<?= $videoHeight ?>">
<?php endif; ?>
<?php endif; ?>

    <style>
        :root {
            color-scheme: dark;
            --bg: #0f172a;
            --panel: rgba(15, 23, 42, 0.88);
            --line: rgba(148, 163, 184, 0.24);
            --text: #e5e7eb;
            --muted: #94a3b8;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background:
                radial-gradient(circle at top, rgba(14, 165, 233, 0.16), transparent 28rem),
                linear-gradient(180deg, #020617 0%, #0f172a 100%);
            color: var(--text);
            font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        main {
            width: min(72rem, calc(100vw - 2rem));
            margin: 0 auto;
            padding: 1.25rem 0 2rem;
        }
        .shell {
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 1.25rem;
            overflow: hidden;
            box-shadow: 0 1.25rem 4rem rgba(0, 0, 0, 0.35);
        }
        header {
            padding: 1.25rem 1.25rem 0;
        }
        h1 {
            margin: 0;
            font-size: clamp(1.5rem, 4vw, 2.5rem);
            line-height: 1.1;
        }
        .description-block {
            padding: 1rem 1.25rem 0;
        }
        .description {
            margin: 0;
            color: var(--muted);
            white-space: pre-line;
        }
        video {
            display: block;
            width: 100%;
            max-height: 78vh;
            background: #000;
            margin-top: 1rem;
        }
        .placeholder {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 14rem;
            margin-top: 1rem;
            background: #000;
            color: var(--muted);
            text-align: center;
            padding: 2rem 1rem;
            font-size: 1.05rem;
            line-height: 1.5;
        }
        .placeholder strong { color: var(--text); }
        .placeholder .detail {
            display: block;
            margin-top: 0.75rem;
            font-size: 0.8rem;
            opacity: 0.7;
            word-break: break-word;
        }
        .progress {
            width: min(24rem, 80vw);
            height: 0.5rem;
            margin: 1rem auto 0.5rem;
            border-radius: 0.25rem;
            background: rgba(148, 163, 184, 0.24);
            overflow: hidden;
        }
        .progress span {
            display: block;
            height: 100%;
            background: #38bdf8;
        }
        .meta {
            padding: 1rem 1.25rem 1.25rem;
            border-top: 1px solid var(--line);
            color: var(--muted);
            font-size: 0.95rem;
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }
        .meta .download {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem;
        }
        .meta .filename {
            font-size: 0.85rem;
            opacity: 0.7;
            word-break: break-all;
        }
        a { color: #7dd3fc; }
    </style>
</head>
<body>
<main>
    <div class="shell">
        <header>
            <h1><?= e($title) ?></h1>
        </header>

<?php if ($isPlayable): ?>
        <video
            controls
            preload="metadata"
<?php if ($posterUrl !== ''): ?>
            poster="<?= e($posterUrl) ?>"
<?php endif; ?>
        >
            <source src="<?= e($playerSrc) ?>" type="<?= e($playerMime) ?>">
            Ваш браузер не поддерживает встроенное воспроизведение этого формата.
        </video>
<?php elseif ($playerMode === 'pending' && $progress === null): ?>
        <div class="placeholder">
            <div>
                <strong>Идёт подготовка к воспроизведению.</strong><br>
                Файл перепаковывается в формат, понятный браузеру. Страница
                обновится сама через полминуты.
            </div>
        </div>
<?php elseif ($playerMode === 'pending' && $progress['state'] === 'running' && $progress['mode'] === 'encode'): ?>
        <div class="placeholder">
            <div>
                <strong>Версия для просмотра готовится: <?= e(number_format($progress['percent'], 0, ',', ' ')) ?>&nbsp;%</strong>
                <div class="progress"><span style="width: <?= (int) round($progress['percent']) ?>%"></span></div>
<?php if ($progress['eta_seconds'] !== null): ?>
                Осталось примерно <?= e(format_eta($progress['eta_seconds'])) ?>.
<?php else: ?>
                Кодирование только началось.
<?php endif; ?>
                Страница обновляется сама.
            </div>
        </div>
<?php elseif ($playerMode === 'pending' && $progress['mode'] === 'encode'): ?>
        <div class="placeholder">
            <div>
                <strong>Версия для просмотра ждёт своей очереди.</strong><br>
<?php if ($progress['ahead'] > 0): ?>
                Перед ней в очереди: <?= (int) $progress['ahead'] ?>.
<?php else: ?>
                Она первая в очереди.
<?php endif; ?>
                Кодирование одного фильма занимает от 40 минут до нескольких часов.
                Страница обновляется сама.
            </div>
        </div>
<?php elseif ($playerMode === 'pending'): ?>
        <div class="placeholder">
            <div>
                <strong>Версия для просмотра готовится.</strong><br>
                Это займёт несколько минут. Страница обновляется сама.
            </div>
        </div>
<?php elseif ($playerMode === 'failed'): ?>
        <div class="placeholder">
            <div>
                <strong>Посмотреть это видео в браузере не получится.</strong><br>
                <?= e($failReason) ?> Оригинал можно скачать по ссылке ниже.
<?php if ($failDetail !== ''): ?>
                <span class="detail"><?= e($failDetail) ?></span>
<?php endif; ?>
            </div>
        </div>
<?php else: ?>
        <div class="placeholder">
            <div>
                <strong>Воспроизведение данного файла здесь невозможно.</strong>
            </div>
        </div>
<?php endif; ?>

<?php if ($description !== ''): ?>
        <div class="description-block">
            <p class="description"><?= e($description) ?></p>
        </div>
<?php endif; ?>

        <div class="meta">
<?php if ($playerMode === 'lite'): ?>
            <div class="download">
                📥 <a href="<?= e($liteDownloadUrl) ?>" download="<?= e($liteFilename) ?>">Скачать лёгкую версию</a>
                <span>(<?= e(format_size($liteSize)) ?><?= $liteQuality !== '' ? ', ' . $liteQuality : '' ?>)</span>
            </div>
<?php endif; ?>
            <div class="download">
                📥 <a href="<?= e($downloadUrl) ?>" download="<?= e($filename) ?>"><?= $playerMode === 'lite' ? 'Скачать оригинал' : 'Скачать файл' ?></a>
<?php if ($originalSize > 0): ?>
                <span>(<?= e(format_size($originalSize)) ?>)</span>
<?php endif; ?>
<?php if ($filename !== ''): ?>
                <span class="filename"><?= e($filename) ?></span>
<?php endif; ?>
            </div>
        </div>
    </div>
</main>
</body>
</html>
