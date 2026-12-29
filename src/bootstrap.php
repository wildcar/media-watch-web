<?php

declare(strict_types=1);

require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/Streamer.php';
require_once __DIR__ . '/LiteProfile.php';
require_once __DIR__ . '/LiteQueue.php';
require_once __DIR__ . '/LiteRunner.php';

function app_root(): string
{
    return dirname(__DIR__);
}

function app_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $root = app_root();
    $config = [
        'base_url' => getenv('MEDIA_WATCH_BASE_URL') ?: 'https://v.sitename.org',
        'db_path' => getenv('MEDIA_WATCH_DB_PATH') ?: $root . '/var/media_watch.sqlite',
        'media_roots' => app_parse_media_roots(getenv('MEDIA_WATCH_MEDIA_ROOTS') ?: ''),
        'site_name' => getenv('MEDIA_WATCH_SITE_NAME') ?: 'Media Watch',
        'api_token' => getenv('MEDIA_WATCH_API_TOKEN') ?: '',
        'share_dir' => getenv('MEDIA_WATCH_SHARE_DIR') ?: '/mnt/storage/Media/Video/Share',
        // When true, the streamer hands file delivery to Apache via the
        // X-Sendfile header instead of streaming bytes through PHP. This
        // is the only way the browser sees a real Content-Length: PHP-FPM
        // forces Transfer-Encoding: chunked otherwise, and the download
        // dialog shows no progress / no ETA. Requires mod_xsendfile on
        // the host (see env.md for install steps).
        'use_xsendfile' => filter_var(
            getenv('MEDIA_WATCH_USE_XSENDFILE') ?: '',
            FILTER_VALIDATE_BOOLEAN
        ),

        // --- Lite copies (see AGENTS/SPEC.md, "Lite copies") ---------
        // Master switch. Off: the app behaves as before (remux into
        // Share/), no lite job is created or handed out.
        'lite_enabled' => app_env_bool('MEDIA_WATCH_LITE_ENABLED', false),
        // Bearer token of the encode worker. Empty: the worker endpoints
        // under /api/lite/ answer 503. Never reuse the bot's api_token.
        'worker_token' => getenv('MEDIA_WATCH_WORKER_TOKEN') ?: '',
        // Directory the worker's network share points at. Job paths are
        // sent relative to it (`Video/Movie/x.mkv`).
        'media_base' => getenv('MEDIA_WATCH_MEDIA_BASE') ?: '/mnt/storage/Media',
        // Unfinished copies. Must be on the same filesystem as the media
        // and outside every Plex library. Empty: <media_base>/Video/.lite-tmp
        'lite_tmp_dir' => getenv('MEDIA_WATCH_LITE_TMP_DIR') ?: '',
        // Encode profile.
        'lite_height' => app_env_int('MEDIA_WATCH_LITE_HEIGHT', 1080),
        'lite_crf' => app_env_int('MEDIA_WATCH_LITE_CRF', 22),
        'lite_maxrate_kbps' => app_env_int('MEDIA_WATCH_LITE_MAXRATE_KBPS', 5000),
        'lite_preset' => getenv('MEDIA_WATCH_LITE_PRESET') ?: 'medium',
        // A source whose H.264 video is at or below this bitrate is "already
        // light": it gets a stream copy instead of an encode.
        'lite_light_kbps' => app_env_int('MEDIA_WATCH_LITE_LIGHT_KBPS', 6000),
        // On: light sources are encoded too instead of stream-copied.
        'lite_encode_all' => app_env_bool('MEDIA_WATCH_LITE_ENCODE_ALL', false),
        // Queue rules.
        'lite_lease_seconds' => app_env_int('MEDIA_WATCH_LITE_LEASE_SECONDS', 300),
        'lite_min_free_gb' => app_env_int('MEDIA_WATCH_LITE_MIN_FREE_GB', 50),
        'lite_max_attempts' => app_env_int('MEDIA_WATCH_LITE_MAX_ATTEMPTS', 3),
        // The server encodes by itself (bin/lite-local.php) once no worker
        // has asked for a job for this many seconds.
        'lite_local_enabled' => app_env_bool('MEDIA_WATCH_LITE_LOCAL_ENABLED', true),
        'lite_local_idle_seconds' => app_env_int('MEDIA_WATCH_LITE_LOCAL_IDLE_SECONDS', 180),
        'ffmpeg_bin' => getenv('MEDIA_WATCH_FFMPEG_BIN') ?: 'ffmpeg',
        'ffprobe_bin' => getenv('MEDIA_WATCH_FFPROBE_BIN') ?: 'ffprobe',
    ];

    $localConfigPath = $root . '/config.local.php';
    if (is_file($localConfigPath)) {
        $override = require $localConfigPath;
        if (is_array($override)) {
            $config = array_replace($config, $override);
        }
    }

    $config['base_url'] = rtrim((string) $config['base_url'], '/');
    $config['db_path'] = (string) $config['db_path'];
    $config['site_name'] = (string) $config['site_name'];
    $config['api_token'] = (string) ($config['api_token'] ?? '');
    $config['share_dir'] = rtrim((string) ($config['share_dir'] ?? ''), DIRECTORY_SEPARATOR);
    $config['media_roots'] = app_normalize_media_roots($config['media_roots']);
    $config['worker_token'] = (string) ($config['worker_token'] ?? '');
    $config['media_base'] = rtrim((string) ($config['media_base'] ?? ''), DIRECTORY_SEPARATOR);
    $config['lite_tmp_dir'] = rtrim((string) ($config['lite_tmp_dir'] ?? ''), DIRECTORY_SEPARATOR);
    if ($config['lite_tmp_dir'] === '') {
        $config['lite_tmp_dir'] = $config['media_base'] . '/Video/.lite-tmp';
    }

    return $config;
}

function app_env_bool(string $name, bool $default): bool
{
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }
    return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
}

function app_env_int(string $name, int $default): int
{
    $raw = getenv($name);
    return $raw === false || $raw === '' || !is_numeric($raw) ? $default : (int) $raw;
}

function app_storage(): MediaWatchStorage
{
    static $storage = null;
    if ($storage !== null) {
        return $storage;
    }

    $config = app_config();
    $storage = new MediaWatchStorage(
        $config['db_path'],
        $config['media_roots'],
        $config['share_dir']
    );
    $storage->attachLite(new MediaWatchLiteQueue($storage, new MediaWatchLiteProfile($config), $config));
    return $storage;
}

function app_lite(): MediaWatchLiteQueue
{
    return app_storage()->lite();
}

/** `3,4 ГБ` / `812 МБ` — sizes on the watch page. */
function format_size(int $bytes): string
{
    if ($bytes >= 1024 ** 3) {
        return number_format($bytes / 1024 ** 3, 1, ',', ' ') . ' ГБ';
    }
    return number_format(max(1, (int) round($bytes / 1024 ** 2)), 0, ',', ' ') . ' МБ';
}

/**
 * The usual name of a frame size (`1080p`, `720p`…), or '' for small frames.
 * Films lose their black bars, on any side, so neither side alone tells the
 * class: the frame is fitted into 16:9 and gets the nearest standard height.
 */
function quality_label(int $width, int $height): string
{
    $lines = max(min($width, $height), max($width, $height) * 9 / 16);
    return match (true) {
        $lines >= 1800 => '2160p',
        $lines >= 1260 => '1440p',
        $lines >= 900 => '1080p',
        $lines >= 640 => '720p',
        $lines >= 528 => '576p',
        $lines >= 400 => '480p',
        default => '',
    };
}

/** `1 ч 20 мин` / `35 мин` / `меньше минуты`. */
function format_eta(int $seconds): string
{
    if ($seconds < 60) {
        return 'меньше минуты';
    }
    $hours = intdiv($seconds, 3600);
    $minutes = (int) round(($seconds % 3600) / 60);
    if ($minutes === 60) {
        $hours++;
        $minutes = 0;
    }
    if ($hours === 0) {
        return $minutes . ' мин';
    }
    return $minutes === 0 ? $hours . ' ч' : $hours . ' ч ' . $minutes . ' мин';
}

function app_parse_media_roots(string $value): array
{
    if ($value === '') {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', $value))));
}

function app_normalize_media_roots(mixed $roots): array
{
    if (!is_array($roots)) {
        return [];
    }

    $normalized = [];
    foreach ($roots as $root) {
        if (!is_string($root)) {
            continue;
        }
        $trimmed = rtrim(trim($root), DIRECTORY_SEPARATOR);
        if ($trimmed === '') {
            continue;
        }
        $normalized[] = $trimmed;
    }

    return array_values(array_unique($normalized));
}

function full_url(string $path): string
{
    return app_config()['base_url'] . '/' . ltrim($path, '/');
}

function request_id(): string
{
    $id = $_GET['id'] ?? '';
    return is_string($id) ? trim($id) : '';
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

