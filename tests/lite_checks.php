<?php

declare(strict_types=1);

/**
 * Lite-copy checks, included at the end of api_smoke.php (it brings
 * `call`, `assert_eq`, `make_clip`, `wait_until`, `$root`, `$tmp`).
 *
 * Starts a second `php -S` with lite copies on and its own media tree,
 * then walks the three registration paths, the worker protocol, lease
 * expiry, the takeover of a job the server encodes itself, refusal of a
 * bad output, purge / sweep, re-registration and the source choice while
 * records move from Share/ to lite copies.
 *
 * Needs ffmpeg with libx264 and libx265; skipped without.
 */

const LITE_PORT = 18766;
const WORKER_TOKEN = 'smoke-worker-token';

require_once $root . '/src/bootstrap.php';

// --- Rules that need no file: classification and the ffmpeg arguments ---

$profile = new MediaWatchLiteProfile([
    'lite_height' => 1080, 'lite_crf' => 22, 'lite_maxrate_kbps' => 5000, 'lite_preset' => 'medium',
    'lite_light_kbps' => 6000, 'lite_encode_all' => false,
]);
$mkProbe = static function (array $video = [], array $audio = null, string $format = 'matroska,webm'): array {
    return [
        'format' => $format, 'duration' => 7200.0, 'size' => 4_000_000_000, 'bit_rate' => 4_500_000,
        'video' => $video + [
            'index' => 0, 'codec' => 'h264', 'pix_fmt' => 'yuv420p', 'width' => 1920, 'height' => 1080,
            'interlaced' => false, 'hdr' => false, 'transfer' => 'bt709', 'bit_rate' => 4_000_000,
            'fps' => 23.976, 'dv_profile' => 0,
        ],
        'audio' => $audio ?? [[
            'index' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'rus',
            'default' => true, 'sample_rate' => 48000, 'bit_rate' => 640_000,
        ]],
    ];
};
$aac = static fn(int $index, string $lang, int $channels = 2, bool $default = false): array => [
    'index' => $index, 'codec' => 'aac', 'channels' => $channels, 'language' => $lang,
    'default' => $default, 'sample_rate' => 48000, 'bit_rate' => 128_000,
];

assert_eq('remux', $profile->classify($mkProbe())['mode'], 'rule: light H.264 in mkv → fast copy');
assert_eq('encode', $profile->classify($mkProbe(['bit_rate' => 7_000_000]))['mode'], 'rule: 7 Mbit/s H.264 → encode');
assert_eq('encode', $profile->classify($mkProbe(['codec' => 'hevc']))['mode'], 'rule: HEVC → encode');
assert_eq('encode', $profile->classify($mkProbe(['pix_fmt' => 'yuv420p10le']))['mode'], 'rule: 10-bit H.264 → encode');
assert_eq('encode', $profile->classify($mkProbe(['width' => 3840, 'height' => 2160]))['mode'], 'rule: 4K → encode');
assert_eq('encode', $profile->classify($mkProbe(['interlaced' => true]))['mode'], 'rule: interlaced → encode');
assert_eq(
    'not_needed',
    $profile->classify($mkProbe([], [$aac(1, 'rus')], 'mov,mp4,m4a,3gp,3g2,mj2'))['status'],
    'rule: light H.264 + stereo AAC in mp4 → original plays'
);
assert_eq(
    'remux',
    $profile->classify($mkProbe([], [$aac(1, 'rus', 6)], 'mov,mp4,m4a,3gp,3g2,mj2'))['mode'],
    'rule: mp4 with 5.1 AAC → fast copy (the old rule played it silent)'
);
assert_eq(
    'encode',
    $profile->classify($mkProbe(['codec' => 'hevc'], [$aac(1, 'rus')], 'mov,mp4,m4a,3gp,3g2,mj2'))['mode'],
    'rule: mp4 with HEVC → encode (the old rule called it playable)'
);
assert_eq(
    'remux',
    $profile->classify($mkProbe([], [$aac(1, 'eng'), $aac(2, 'rus')], 'mov,mp4,m4a,3gp,3g2,mj2'))['mode'],
    'rule: mp4 whose Russian track is not the first → fast copy'
);
$dv5 = $profile->classify($mkProbe(['codec' => 'hevc', 'dv_profile' => 5]));
assert_eq('failed', $dv5['status'], 'rule: Dolby Vision profile 5 → failed');
assert_eq(true, str_starts_with($dv5['error'], 'dv5:'), 'rule: Dolby Vision failure names its reason');
assert_eq('failed', $profile->classify(['video' => null] + $mkProbe())['status'], 'rule: no video stream → failed');

$everything = new MediaWatchLiteProfile([
    'lite_height' => 1080, 'lite_crf' => 22, 'lite_maxrate_kbps' => 5000, 'lite_preset' => 'medium',
    'lite_light_kbps' => 6000, 'lite_encode_all' => true,
]);
assert_eq('encode', $everything->classify($mkProbe())['mode'], 'rule: encode-all turns the fast copy into an encode');

assert_eq(2, $profile->pickAudio($mkProbe([], [$aac(1, 'eng', 2, true), $aac(2, 'rus')]))['index'], 'audio: Russian track wins');
assert_eq(2, $profile->pickAudio($mkProbe([], [$aac(1, 'eng'), $aac(2, 'jpn', 2, true)]))['index'], 'audio: else the default track');
assert_eq(1, $profile->pickAudio($mkProbe([], [$aac(1, 'eng'), $aac(2, 'jpn')]))['index'], 'audio: else the first track');

assert_eq([1920, 1080], $profile->targetSize(3840, 2160), 'size: 4K → 1920x1080');
assert_eq([1920, 800], $profile->targetSize(3840, 1600), 'size: 4K scope → 1920x800');
assert_eq([1280, 720], $profile->targetSize(1280, 720), 'size: small sources are not enlarged');
assert_eq([1080, 1920], $profile->targetSize(2160, 3840), 'size: portrait 4K fits the box turned on its side');
assert_eq([718, 404], $profile->targetSize(719, 405), 'size: odd sides become even');

$args = $profile->encodeArgs($mkProbe(
    ['codec' => 'hevc', 'pix_fmt' => 'yuv420p10le', 'width' => 3840, 'height' => 2160, 'hdr' => true, 'interlaced' => true],
    [$aac(1, 'eng'), ['index' => 2] + $mkProbe()['audio'][0]]
));
$joined = implode(' ', $args);
$vf = $args[array_search('-vf', $args, true) + 1];
assert_eq(true, str_starts_with($vf, 'yadif,scale=1920:1080'), 'argv: deinterlace, then scale');
assert_eq(true, str_contains($vf, 'tonemap=tonemap=hable'), 'argv: HDR is tone-mapped');
assert_eq(true, str_contains($joined, '-map 0:0 -map 0:2 '), 'argv: maps the video and the Russian track');
assert_eq(
    true,
    str_contains($joined, '-c:v libx264 -preset medium -crf 22 -maxrate 5000k -bufsize 10000k -profile:v high -level 4.1 -pix_fmt yuv420p'),
    'argv: the approved video profile'
);
assert_eq(true, str_contains($joined, '-c:a aac -b:a 192k -ac 2'), 'argv: stereo AAC 192k');
assert_eq(true, str_ends_with($joined, '-movflags +faststart -progress pipe:1 -nostats -f mp4 {out}'), 'argv: faststart mp4 to {out}');
assert_eq(1, count(array_keys($args, '{in}', true)), 'argv: one {in}');
assert_eq(false, in_array('-vf', $profile->encodeArgs($mkProbe(['bit_rate' => 9_000_000])), true), 'argv: plain 1080p needs no filter');

// --- Everything below needs real files ---

$liteRoot = $tmp . '/lite';
$base = $liteRoot . '/Media';
$liteDb = $liteRoot . '/db.sqlite';
$liteTmp = $base . '/Video/.lite-tmp';
foreach ([
    [3840, 1600, '2160p'], [1920, 1080, '1080p'], [1920, 800, '1080p'], [1440, 1080, '1080p'], [1080, 1920, '1080p'],
    [1280, 720, '720p'], [1248, 520, '720p'], [960, 720, '720p'], [720, 576, '576p'], [1024, 432, '576p'],
    [854, 480, '480p'], [640, 480, '480p'], [320, 240, ''], [0, 0, ''],
] as [$w, $h, $label]) {
    assert_eq($label, quality_label($w, $h), "quality label: $w x $h");
}

foreach (['Movie', 'Series/Show.S02', 'Series/Heavy.S01', 'Clip'] as $dir) {
    mkdir($base . '/Video/' . $dir, 0777, true);
}
mkdir($liteRoot . '/share', 0777, true);

/** Test clip: `$video` and `$audio` are ffmpeg output options. */
function lite_clip(string $path, string $video, string $audio, int $seconds = 2): bool {
    exec(sprintf(
        'ffmpeg -nostdin -y -v error -f lavfi -i testsrc=d=%d:s=320x240:r=25 -f lavfi -i sine=d=%d '
        . '%s %s -shortest %s 2>&1',
        $seconds, $seconds, $video, $audio, escapeshellarg($path)
    ), $out, $rc);
    return $rc === 0 && is_file($path);
}

/** @return array{video:array<string,mixed>,audio:list<array<string,mixed>>,duration:float} */
function lite_probe(string $path): array {
    $json = json_decode((string) shell_exec(sprintf(
        'ffprobe -v error -of json -show_format -show_streams %s 2>/dev/null', escapeshellarg($path)
    )), true) ?: [];
    $out = ['video' => [], 'audio' => [], 'duration' => (float) ($json['format']['duration'] ?? 0)];
    foreach ($json['streams'] ?? [] as $stream) {
        if ($stream['codec_type'] === 'video') {
            $out['video'] = $stream;
        } elseif ($stream['codec_type'] === 'audio') {
            $out['audio'][] = $stream;
        }
    }
    return $out;
}

/** Run a claimed job with the real ffmpeg, the way the worker does. */
function lite_run_job(array $job, string $base): int {
    $cmd = 'ffmpeg';
    foreach ($job['argv'] as $arg) {
        $arg = match ($arg) {
            '{in}' => $base . '/' . $job['source'],
            '{out}' => $base . '/' . $job['output'],
            default => $arg,
        };
        $cmd .= ' ' . escapeshellarg($arg);
    }
    exec($cmd . ' >/dev/null 2>&1', $out, $rc);
    return $rc;
}

/** GET a page or a stream from the lite server. @return array{0:int,1:string,2:string} code, body, content-type */
function lite_get(string $path, bool $headOnly = false): array {
    $ch = curl_init('http://127.0.0.1:' . LITE_PORT . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_NOBODY => $headOnly]);
    $body = curl_exec($ch);
    $out = [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) $body, (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    curl_close($ch);
    return $out;
}

function lite_row(string $dbPath, string $id): array {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $stmt = $pdo->prepare('SELECT * FROM records WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function lite_sql(string $dbPath, string $sql, array $params = []): void {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->prepare($sql)->execute($params);
}

function lite_register(string $path, string $mediaId, string $kind = 'movie'): array {
    [$code, $body] = call('POST', '/api/register', [
        'path' => $path, 'title' => 'Lite ' . $mediaId, 'kind' => $kind, 'media_id' => $mediaId,
    ], TOKEN);
    assert_eq(200, $code, "register $mediaId → 200");
    return $body['records'];
}

$x264 = '-c:v libx264 -pix_fmt yuv420p';
$x265 = '-c:v libx265 -pix_fmt yuv420p -x265-params log-level=error';
$hdr = '-c:v libx265 -pix_fmt yuv420p10le -x265-params log-level=error '
    . '-color_primaries bt2020 -color_trc smpte2084 -colorspace bt2020nc';
$movie = $base . '/Video/Movie';
$clipsOk = lite_clip("$movie/Fits.mp4", $x264, '-c:a aac -ac 2')
    && lite_clip("$movie/Light.mkv", $x264, '-c:a ac3')
    && lite_clip("$movie/Heavy.mkv", $x265, '-c:a ac3')
    && lite_clip("$movie/Hdr.mkv", $hdr, '-c:a ac3', 4)
    && lite_clip("$movie/Hevc.mp4", $x265 . ' -tag:v hvc1', '-c:a aac -ac 2')
    && lite_clip("$movie/Local.mkv", $x265, '-c:a ac3')
    && lite_clip("$movie/Taken.mkv", $x265, '-c:a ac3')
    && lite_clip("$movie/Stubborn.mkv", $x265, '-c:a ac3')
    && lite_clip("$movie/Backlog.mkv", $x265, '-c:a ac3')
    && lite_clip("$movie/Worker.mkv", $x265, '-c:a ac3')
    && lite_clip("$base/Video/Series/Show.S02/Show.S02E01.mkv", $x264, '-c:a ac3')
    && lite_clip("$base/Video/Series/Show.S02/Show.S02E02.mkv", $x264, '-c:a ac3')
    && lite_clip("$base/Video/Series/Heavy.S01/Heavy.S01E02.mkv", $x265, '-c:a ac3')
    && lite_clip("$base/Video/Series/Heavy.S01/Heavy.S01E01.mkv", $x265, '-c:a ac3');
if (!$clipsOk) {
    echo "skip: lite-copy file checks (ffmpeg with libx264 and libx265 not available)\n";
    return;
}

$liteEnv = [
    'PATH' => getenv('PATH'),
    'MEDIA_WATCH_BASE_URL' => 'http://127.0.0.1:' . LITE_PORT,
    'MEDIA_WATCH_DB_PATH' => $liteDb,
    'MEDIA_WATCH_MEDIA_ROOTS' => "$base/Video/Movie,$base/Video/Series,$base/Video/Clip",
    'MEDIA_WATCH_SITE_NAME' => 'Smoke',
    'MEDIA_WATCH_API_TOKEN' => TOKEN,
    'MEDIA_WATCH_SHARE_DIR' => $liteRoot . '/share',
    'MEDIA_WATCH_PHP_CLI' => PHP_BINARY,
    'MEDIA_WATCH_LITE_ENABLED' => '1',
    'MEDIA_WATCH_WORKER_TOKEN' => WORKER_TOKEN,
    'MEDIA_WATCH_MEDIA_BASE' => $base,
    'MEDIA_WATCH_LITE_PRESET' => 'ultrafast',
    'MEDIA_WATCH_LITE_MIN_FREE_GB' => '0',
    'MEDIA_WATCH_LITE_LOCAL_IDLE_SECONDS' => '0',
];
// The scripts under bin/ read the same settings from the environment.
foreach ($liteEnv as $key => $value) {
    putenv("$key=$value");
}
$liteProc = proc_open(
    sprintf('exec php -S 127.0.0.1:%d -t %s', LITE_PORT, escapeshellarg($root . '/public')),
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $litePipes,
    $root,
    $liteEnv,
);
register_shutdown_function(static function () use ($liteProc): void {
    if (is_resource($liteProc)) {
        proc_terminate($liteProc);
        proc_close($liteProc);
    }
});
for ($i = 0; $i < 50; $i++) {
    $sock = @fsockopen('127.0.0.1', LITE_PORT, $errno, $errstr, 0.2);
    if ($sock) { fclose($sock); break; }
    usleep(100_000);
}
$apiPort = LITE_PORT;

/** Run a script from bin/ with extra environment; returns [exit code, output]. */
$bin = static function (string $script, string $args = '', array $env = []) use ($root): array {
    $prefix = '';
    foreach ($env as $key => $value) {
        $prefix .= $key . '=' . escapeshellarg((string) $value) . ' ';
    }
    exec(sprintf('%s%s %s %s 2>&1', $prefix, escapeshellarg(PHP_BINARY), escapeshellarg("$root/bin/$script"), $args), $out, $rc);
    return [$rc, implode("\n", $out)];
};

// L1) Three paths at registration.
$r = lite_register("$movie/Fits.mp4", 'rt-8000001')[0];
assert_eq('not_needed', $r['lite_status'], 'path 1: fitting mp4 needs no copy');
assert_eq(false, is_file("$movie/Fits.lite.mp4"), 'path 1: no lite copy is written');
[$code, $page] = lite_get('/watch.php?id=rt-8000001');
assert_eq(true, str_contains($page, '<video') && !str_contains($page, 'share=1'), 'path 1: the page plays the original');

$r = lite_register("$movie/Light.mkv", 'rt-8000002')[0];
assert_eq(['pending', 'remux'], [$r['lite_status'], $r['lite_mode']], 'path 2: light mkv gets a fast copy');
$ready = wait_until(static fn() => (lite_row($liteDb, 'rt-8000002')['lite_status'] ?? '') === 'ready', 60);
assert_eq(true, $ready, 'path 2: the server wrote the fast copy by itself');
$copy = lite_probe("$movie/Light.lite.mp4");
assert_eq(['h264', 'aac', 2], [$copy['video']['codec_name'], $copy['audio'][0]['codec_name'], $copy['audio'][0]['channels']], 'path 2: H.264 kept, audio is stereo AAC');
assert_eq('664', substr(sprintf('%o', fileperms("$movie/Light.lite.mp4")), -3), 'path 2: the copy has mode 664');
assert_eq([], glob($liteTmp . '/*'), 'path 2: no temporary file is left');

$r = lite_register("$movie/Heavy.mkv", 'rt-8000003')[0];
assert_eq(['pending', 'encode'], [$r['lite_status'], $r['lite_mode']], 'path 3: HEVC goes to the encode queue');
$r = lite_register("$movie/Hevc.mp4", 'rt-8000004')[0];
assert_eq(['pending', 'encode'], [$r['lite_status'], $r['lite_mode']], 'path 3: mp4 with HEVC is not "playable as is" any more');
[$code, $page] = lite_get('/watch.php?id=rt-8000003');
assert_eq(true, str_contains($page, 'ждёт своей очереди') && str_contains($page, 'http-equiv="refresh"'), 'waiting page: queued, refreshes itself');
assert_eq(true, str_contains($page, 'Скачать файл'), 'waiting page: the original can be downloaded');
assert_eq(404, lite_get('/stream.php?id=rt-8000003&share=1', true)[0], 'waiting: no playable stream yet');

// L2) Worker protocol: auth, claim, one job at a time, heartbeat.
assert_eq(401, call('POST', '/api/lite/claim', ['worker' => 'homepc'], null)[0], 'claim without a token → 401');
assert_eq(401, call('POST', '/api/lite/claim', ['worker' => 'homepc'], TOKEN)[0], 'claim with the bot token → 401');
[$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc', 'encoders' => ['libx264']], WORKER_TOKEN);
assert_eq(200, $code, 'claim → 200');
assert_eq('rt-8000003', $job['record_id'], 'claim: the oldest job comes first');
assert_eq('Video/Movie/Heavy.mkv', $job['source'], 'claim: source is relative to the media share');
assert_eq('Video/.lite-tmp/' . $job['job_id'] . '.mp4', $job['output'], 'claim: output is a temporary file named after the job');
assert_eq(true, in_array('{in}', $job['argv'], true) && in_array('{out}', $job['argv'], true), 'claim: argv has {in} and {out}');
assert_eq(true, $job['duration_seconds'] > 1.5 && $job['lease_seconds'] === 300, 'claim: duration and lease are sent');
assert_eq(204, call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN)[0], 'second claim → 204: one encode at a time');

[$code, $body] = call('POST', "/api/lite/jobs/{$job['job_id']}/heartbeat", ['percent' => 40, 'fps' => 47.5], WORKER_TOKEN);
assert_eq(200, $code, 'heartbeat → 200');
assert_eq(409, call('POST', '/api/lite/jobs/00000000deadbeef/heartbeat', ['percent' => 1], WORKER_TOKEN)[0], 'heartbeat for an unknown job → 409');
assert_eq(401, call('POST', "/api/lite/jobs/{$job['job_id']}/heartbeat", ['percent' => 1], TOKEN)[0], 'heartbeat with the bot token → 401');

[$code, $status] = call('GET', '/api/lite/status?ids=rt-8000003,rt-8000002,rt-nope', null, TOKEN);
assert_eq(200, $code, 'status with the bot token → 200');
assert_eq([true, 1], [$status['enabled'], $status['queue_length']], 'status: enabled, one job waits');
assert_eq(['rt-8000003', 40, 'homepc'], [$status['current']['id'], (int) $status['current']['percent'], $status['current']['worker']], 'status: current job, percent, worker');
assert_eq('homepc', $status['worker']['name'], 'status: the worker was seen');
assert_eq(['running', 'ready'], [$status['records']['rt-8000003']['status'], $status['records']['rt-8000002']['status']], 'status: states of the asked records');
assert_eq(false, isset($status['records']['rt-nope']), 'status: unknown ids are left out');
$raw = (string) file_get_contents('http://127.0.0.1:' . LITE_PORT . '/api.php/api/lite/status', false, stream_context_create([
    'http' => ['header' => 'Authorization: Bearer ' . TOKEN],
]));
assert_eq(true, str_contains($raw, '"records": {}'), 'status without ids: records is an empty JSON object');
[$code, $page] = lite_get('/watch.php?id=rt-8000003');
assert_eq(true, str_contains($page, 'готовится: 40'), 'waiting page shows the percentage');

// L3) Lease expiry: the worker went silent.
file_put_contents($base . '/' . $job['output'], 'half-written');
lite_sql($liteDb, 'UPDATE records SET lite_lease_until = :t WHERE id = "rt-8000003"', [':t' => time() - 1]);
[$code, $status] = call('GET', '/api/lite/status?ids=rt-8000003', null, WORKER_TOKEN);
assert_eq('pending', $status['records']['rt-8000003']['status'], 'expired lease: the job is back in the queue');
assert_eq(false, is_file($base . '/' . $job['output']), 'expired lease: the temporary file is removed');
assert_eq(409, call('POST', "/api/lite/jobs/{$job['job_id']}/heartbeat", ['percent' => 50], WORKER_TOKEN)[0], 'expired lease: the late worker is told to stop');
assert_eq(409, call('POST', "/api/lite/jobs/{$job['job_id']}/complete", [], WORKER_TOKEN)[0], 'expired lease: its result is not accepted');

// L4) Source choice while moving off Share/: lite copy, then the share
//     file, then the original.
$shareFile = $liteRoot . '/share/rt-8000003.mp4';
copy("$movie/Fits.mp4", $shareFile);
lite_sql($liteDb, 'UPDATE records SET share_path = :p, remux_status = "ready" WHERE id = "rt-8000003"', [':p' => $shareFile]);
[$code, $page] = lite_get('/watch.php?id=rt-8000003');
assert_eq(true, str_contains($page, '<video') && str_contains($page, 'share=1'), 'transition: the share file plays while the lite copy waits');
lite_sql($liteDb, 'UPDATE records SET remux_status = "not_needed" WHERE id = "rt-8000004"');
[$code, $page] = lite_get('/watch.php?id=rt-8000004');
assert_eq(true, str_contains($page, '<video') && !str_contains($page, 'share=1'), 'transition: a record that played its original keeps playing it');
lite_sql($liteDb, 'UPDATE records SET remux_status = "" WHERE id = "rt-8000004"');

// L5) Claim again, encode for real, complete.
[$code, $job2] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
assert_eq(true, $code === 200 && $job2['record_id'] === 'rt-8000003' && $job2['job_id'] !== $job['job_id'], 'claim after expiry: same record, new job id');
assert_eq(0, lite_run_job($job2, $base), 'ffmpeg runs the argv from the server');
[$code, $body] = call('POST', "/api/lite/jobs/{$job2['job_id']}/complete", [], WORKER_TOKEN);
assert_eq([200, 'ready'], [$code, $body['status'] ?? ''], 'complete → ready');
$copy = lite_probe("$movie/Heavy.lite.mp4");
assert_eq(['h264', 'yuv420p'], [$copy['video']['codec_name'], $copy['video']['pix_fmt']], 'encoded copy: H.264 yuv420p');
assert_eq(['aac', 2, 1], [$copy['audio'][0]['codec_name'], $copy['audio'][0]['channels'], count($copy['audio'])], 'encoded copy: one stereo AAC track');
assert_eq(true, abs($copy['duration'] - 2.0) < 0.5, 'encoded copy: same duration');
assert_eq('664', substr(sprintf('%o', fileperms("$movie/Heavy.lite.mp4")), -3), 'encoded copy: mode 664');
assert_eq([], glob($liteTmp . '/*'), 'encoded copy: temporary file moved away');
assert_eq(false, is_file($shareFile), 'transition: the share file is deleted once the lite copy is ready');
assert_eq('', lite_row($liteDb, 'rt-8000003')['share_path'], 'transition: share_path is cleared');
[$code, $page] = lite_get('/watch.php?id=rt-8000003');
assert_eq(true, str_contains($page, '<video') && str_contains($page, 'share=1'), 'ready: the page plays the lite copy');
assert_eq(true, str_contains($page, 'Скачать лёгкую версию') && str_contains($page, 'Скачать оригинал'), 'ready: two download links');
assert_eq(false, str_contains($page, '1080p'), 'ready: a small copy is not labelled 1080p');
foreach ([[1248, 520, '720p'], [1920, 1080, '1080p'], [320, 240, '']] as [$w, $h, $label]) {
    lite_sql($liteDb, "UPDATE records SET video_width = $w, video_height = $h, lite_mode = 'remux' WHERE id = 'rt-8000003'");
    [$code, $page] = lite_get('/watch.php?id=rt-8000003');
    preg_match_all('/<span>\(([^()]*)\)<\/span>/u', $page, $m);
    $tail = $label === '' ? '' : ", $label";
    assert_eq(true, count($m[1]) === 2 && str_ends_with($m[1][0], "Б$tail") && str_ends_with($m[1][1], "Б$tail"), "ready: $w x $h, both links say '$label'");
}
[$code, , $type] = lite_get('/stream.php?id=rt-8000003&share=1', true);
assert_eq([200, 'video/mp4'], [$code, $type], 'ready: ?share=1 serves the lite copy');

// L6) A bad output is refused; a job that keeps failing ends as failed.
[$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
assert_eq('rt-8000004', $job['record_id'], 'next job in the queue');
copy("$movie/Hdr.mkv", $base . '/' . $job['output']);   // wrong codec, wrong length
[$code, $body] = call('POST', "/api/lite/jobs/{$job['job_id']}/complete", [], WORKER_TOKEN);
assert_eq([422, 'verification_failed'], [$code, $body['error'] ?? ''], 'a file that fails the check → 422');
assert_eq('failed', lite_row($liteDb, 'rt-8000004')['lite_status'], 'refused output: the record is failed');
[$code, $status] = call('GET', '/api/lite/status?ids=rt-8000004', null, TOKEN);
assert_eq(true, str_contains($status['records']['rt-8000004']['reason'], 'не получилось'), 'status: a failed record carries a reason for people');
assert_eq([false, false], [is_file($base . '/' . $job['output']), is_file("$movie/Hevc.lite.mp4")], 'refused output: nothing is kept');
[$code, $page] = lite_get('/watch.php?id=rt-8000004');
assert_eq(true, str_contains($page, 'в браузере не получится') && str_contains($page, 'Скачать файл'), 'failed page: says so, offers the original');

lite_register("$movie/Stubborn.mkv", 'rt-8000005');
foreach ([1, 2, 3] as $attempt) {
    [$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
    assert_eq('rt-8000005', $job['record_id'] ?? '', "attempt $attempt: the job is handed out");
    [$code] = call('POST', "/api/lite/jobs/{$job['job_id']}/fail", ['error' => 'ffmpeg rc=1: boom'], WORKER_TOKEN);
    assert_eq(200, $code, "attempt $attempt: fail → 200");
}
$row = lite_row($liteDb, 'rt-8000005');
assert_eq(['failed', 'ffmpeg rc=1: boom'], [$row['lite_status'], $row['lite_error']], 'three failures: the job stays failed with its reason');
assert_eq(204, call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN)[0], 'three failures: not handed out again');

// L7) HDR: the tone-mapping chain runs here and yields 8-bit video.
lite_register("$movie/Hdr.mkv", 'rt-8000006');
[$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
assert_eq(true, str_contains(implode(' ', $job['argv'] ?? []), 'tonemap'), 'HDR source: argv carries the tone-mapping chain');
assert_eq(0, lite_run_job($job, $base), 'HDR source: ffmpeg accepts the chain');
assert_eq(200, call('POST', "/api/lite/jobs/{$job['job_id']}/complete", [], WORKER_TOKEN)[0], 'HDR source: copy accepted');
assert_eq('yuv420p', lite_probe("$movie/Hdr.lite.mp4")['video']['pix_fmt'], 'HDR source: the copy is 8-bit');

// L8) The server encodes by itself when the worker is away.
lite_register("$movie/Local.mkv", 'rt-8000007');
[$rc, $out] = $bin('lite-local.php', '', ['MEDIA_WATCH_LITE_LOCAL_IDLE_SECONDS' => 3600]);
assert_eq(true, $rc === 0 && str_contains($out, 'leaving the queue to it'), 'local: waits while the worker was seen recently');
[$rc, $out] = $bin('lite-local.php', '', ['MEDIA_WATCH_LITE_MIN_FREE_GB' => 100000000]);
assert_eq('pending', lite_row($liteDb, 'rt-8000007')['lite_status'], 'no job is taken while the disk is short of free space');
[$rc, $out] = $bin('lite-local.php');
assert_eq(0, $rc, 'local: encodes once the worker has been away');
assert_eq('ready', lite_row($liteDb, 'rt-8000007')['lite_status'], 'local: the record is ready');
assert_eq(true, is_file("$movie/Local.lite.mp4"), 'local: the copy sits next to the original');

// L9) The worker returns while the server is encoding: under half done
//     the job moves to the worker and the local ffmpeg stops.
lite_register("$movie/Taken.mkv", 'rt-8000008');
lite_sql(
    $liteDb,
    'UPDATE records SET lite_status = "running", lite_worker = "local", lite_job_id = "aaaaaaaaaaaaaaaa",
            lite_percent = 60, lite_lease_until = :t WHERE id = "rt-8000008"',
    [':t' => time() + 300]
);
assert_eq(204, call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN)[0], 'takeover: not past the half-way mark');
lite_sql($liteDb, 'UPDATE records SET lite_status = "pending", lite_worker = "", lite_job_id = "", lite_percent = 0 WHERE id = "rt-8000008"');

$fake = $liteRoot . '/slow-ffmpeg.sh';
file_put_contents($fake, <<<'SH'
#!/bin/bash
# Stands in for ffmpeg: writes the output, reports slow progress, stops on TERM.
out="${@: -1}"
echo partial > "$out"
trap 'exit 143' TERM
for i in $(seq 1 600); do
    printf 'out_time_us=200000\nfps=5.0\nprogress=continue\n'
    sleep 0.1
done
SH);
chmod($fake, 0755);
$local = proc_open(
    sprintf('exec %s %s', escapeshellarg(PHP_BINARY), escapeshellarg("$root/bin/lite-local.php")),
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $localPipes,
    $root,
    // A 6-second lease makes the local encoder check on its job every 2 s.
    ['MEDIA_WATCH_FFMPEG_BIN' => $fake, 'MEDIA_WATCH_LITE_LEASE_SECONDS' => '6'] + $liteEnv,
);
$started = wait_until(static fn() => (lite_row($liteDb, 'rt-8000008')['lite_worker'] ?? '') === 'local', 10);
assert_eq(true, $started, 'takeover: the server started encoding by itself');
$localJob = lite_row($liteDb, 'rt-8000008')['lite_job_id'];
wait_until(static fn() => is_file("$liteTmp/$localJob.mp4"), 5);
[$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
assert_eq([200, 'rt-8000008'], [$code, $job['record_id'] ?? ''], 'takeover: the worker gets the server\'s job');
assert_eq(true, $job['job_id'] !== $localJob, 'takeover: under a new job id');
$stopped = wait_until(static fn() => !proc_get_status($local)['running'], 15);
assert_eq(true, $stopped, 'takeover: the local encoder stopped');
proc_close($local);
assert_eq(false, is_file("$liteTmp/$localJob.mp4"), 'takeover: the local temporary file is removed');
$row = lite_row($liteDb, 'rt-8000008');
assert_eq(['running', 'homepc', $job['job_id']], [$row['lite_status'], $row['lite_worker'], $row['lite_job_id']], 'takeover: the job now belongs to the worker');
assert_eq(0, lite_run_job($job, $base), 'takeover: the worker encodes the file from the start');
assert_eq(200, call('POST', "/api/lite/jobs/{$job['job_id']}/complete", [], WORKER_TOKEN)[0], 'takeover: and completes it');

// L10) Queue order: new downloads before the backlog, episodes in order.
lite_register("$movie/Backlog.mkv", 'rt-8000009');
lite_sql($liteDb, 'UPDATE records SET lite_status = "", lite_mode = "", lite_path = "" WHERE id = "rt-8000009"');
[$rc, $out] = $bin('backfill-lite.php', '--dry-run');
assert_eq(true, $rc === 0 && str_contains($out, 'rt-8000009') && str_contains($out, 'encode'), 'backfill --dry-run lists what a record needs');
assert_eq('', lite_row($liteDb, 'rt-8000009')['lite_status'], 'backfill --dry-run changes nothing');
[$rc, $out] = $bin('backfill-lite.php');
$row = lite_row($liteDb, 'rt-8000009');
assert_eq([0, 'pending', 1], [$rc, $row['lite_status'], (int) $row['lite_priority']], 'backfill queues the record behind new downloads');
$records = lite_register("$base/Video/Series/Heavy.S01", 'rt-8100000', 'series');
assert_eq(2, count($records), 'heavy series: two episodes registered');
$order = [];
for ($i = 0; $i < 3; $i++) {
    [$code, $job] = call('POST', '/api/lite/claim', ['worker' => 'homepc'], WORKER_TOKEN);
    $order[] = $job['record_id'] ?? '';
    lite_run_job($job, $base);
    call('POST', "/api/lite/jobs/{$job['job_id']}/complete", [], WORKER_TOKEN);
}
assert_eq(['rt-8100000-s01e01', 'rt-8100000-s01e02', 'rt-8000009'], $order, 'order: new episodes in sequence, then the backlog');
[$code, $page] = lite_get('/series.php?id=rt-8100000');
assert_eq(true, $code === 200 && !str_contains($page, 'class="ep-state'), 'series page: ready episodes carry no note');

// L11) Re-registering a series that has copies: no `-2` twins, state kept.
$records = lite_register("$base/Video/Series/Show.S02", 'rt-8200000', 'series');
assert_eq(2, count($records), 'light series: two episodes');
[$code, $page] = lite_get('/series.php?id=rt-8200000');
assert_eq(true, str_contains($page, 'class="ep-state') || lite_row($liteDb, 'rt-8200000-s02e02')['lite_status'] === 'ready', 'series page: an episode in the making is marked');
$ready = wait_until(static fn() => lite_row($liteDb, 'rt-8200000-s02e01')['lite_status'] === 'ready'
    && lite_row($liteDb, 'rt-8200000-s02e02')['lite_status'] === 'ready', 60);
assert_eq(true, $ready, 'light series: both fast copies are written');
$copyMtime = filemtime("$base/Video/Series/Show.S02/Show.S02E01.lite.mp4");
$records = lite_register("$base/Video/Series/Show.S02", 'rt-8200000', 'series');
$ids = array_map(static fn($r) => $r['id'], $records);
sort($ids);
assert_eq(['rt-8200000-s02e01', 'rt-8200000-s02e02'], $ids, 're-register: lite copies are not taken for episodes, no -2 ids');
assert_eq(['ready', 'ready'], array_map(static fn($r) => $r['lite_status'], $records), 're-register: copies stay ready');
clearstatcache();
assert_eq($copyMtime, filemtime("$base/Video/Series/Show.S02/Show.S02E01.lite.mp4"), 're-register: the copy is not rewritten');
[$code, $body] = call('POST', '/api/register', [
    'path' => "$base/Video/Series/Show.S02/Show.S02E01.lite.mp4", 'title' => 'x', 'kind' => 'movie', 'media_id' => 'rt-8200001',
], TOKEN);
assert_eq(400, $code, 'a lite copy itself cannot be registered');

// L12) The source changed (the release was updated): old copy out, new one made.
lite_clip("$base/Video/Series/Show.S02/Show.S02E01.mkv", $x264, '-c:a ac3', 5);
$records = lite_register("$base/Video/Series/Show.S02", 'rt-8200000', 'series');
$ready = wait_until(static fn() => lite_row($liteDb, 'rt-8200000-s02e01')['lite_status'] === 'ready', 60);
assert_eq(true, $ready, 'changed source: a new copy is made');
assert_eq(true, abs(lite_probe("$base/Video/Series/Show.S02/Show.S02E01.lite.mp4")['duration'] - 5.0) < 0.5, 'changed source: the copy matches the new file');

// L12b) Lite copies switched off later: a copy made from a file that has
//       since changed must not keep playing.
lite_clip("$movie/Light.mkv", $x264, '-c:a ac3', 3);
[$rc, $out] = $bin('register.php', '--id=rt-8000002 --file=' . escapeshellarg("$movie/Light.mkv") . ' --title=Light', ['MEDIA_WATCH_LITE_ENABLED' => '0']);
$row = lite_row($liteDb, 'rt-8000002');
assert_eq([0, '', false], [$rc, $row['lite_status'], is_file("$movie/Light.lite.mp4")], 'lite off: the copy of a changed source is dropped');

// L13) A copy found next to a freshly registered file is taken as it is.
lite_sql($liteDb, 'DELETE FROM records WHERE id = "rt-8000007"');
$r = lite_register("$movie/Local.mkv", 'rt-8000007')[0];
assert_eq('ready', $r['lite_status'], 'a valid copy already next to the original is adopted');

// L14) Purge removes the copies and the folder they kept alive.
unlink("$base/Video/Series/Show.S02/Show.S02E01.mkv");
unlink("$base/Video/Series/Show.S02/Show.S02E02.mkv");
[$code, $body] = call('DELETE', '/api/records/rt-8200000?purge=1', null, TOKEN);
assert_eq([200, 2], [$code, $body['lites_removed'] ?? -1], 'purge removes both lite copies');
assert_eq(false, is_dir("$base/Video/Series/Show.S02"), 'purge removes the folder the copies had kept alive');
assert_eq(true, is_dir("$base/Video/Series"), 'purge never removes a media root');

// L15) Sweep: a copy goes with its vanished original; orphans are handled.
unlink("$movie/Heavy.mkv");
file_put_contents("$movie/Ghost.lite.mp4", 'orphan, original gone');
touch("$movie/Ghost.lite.mp4", time() - 7200);
file_put_contents("$movie/Fresh.lite.mp4", 'orphan, but just written');
copy("$movie/Fits.mp4", "$movie/Kept.mkv");
file_put_contents("$movie/Kept.lite.mp4", 'no record, original present');
touch("$movie/Kept.lite.mp4", time() - 7200);
[$rc, $out] = $bin('sweep-missing.php');
assert_eq(0, $rc, 'sweep exits 0');
assert_eq([], lite_row($liteDb, 'rt-8000003'), 'sweep drops the record whose original is gone');
assert_eq(false, is_file("$movie/Heavy.lite.mp4"), 'sweep deletes that record\'s lite copy');
assert_eq(false, is_file("$movie/Ghost.lite.mp4"), 'sweep deletes an orphan copy without an original');
assert_eq(true, is_file("$movie/Fresh.lite.mp4"), 'sweep leaves a copy written within the hour');
assert_eq(true, is_file("$movie/Kept.lite.mp4"), 'sweep leaves an unregistered copy that still has its original');
assert_eq(true, is_file("$movie/Local.lite.mp4"), 'sweep leaves the copies of live records');

// L16) The real worker (worker/lite_worker.py) against this server: claim,
//      encode with the real ffmpeg, complete. Needs Python 3.11+.
exec('python3 -c "import tomllib" 2>/dev/null', $pyOut, $pyRc);
if ($pyRc === 0) {
    lite_register("$movie/Worker.mkv", 'rt-8000010');
    $workerConfig = $liteRoot . '/lite-worker.toml';
    file_put_contents($workerConfig, sprintf(
        "server_url = \"http://127.0.0.1:%d/api.php\"\ntoken = \"%s\"\nmedia_root = \"%s\"\nworker_name = \"smokepc\"\n",
        LITE_PORT, WORKER_TOKEN, $base
    ));
    exec(sprintf(
        'python3 %s --once --config %s 2>&1',
        escapeshellarg("$root/worker/lite_worker.py"),
        escapeshellarg($workerConfig)
    ), $workerOut, $workerRc);
    assert_eq(0, $workerRc, 'worker: exits 0 after one job');
    $row = lite_row($liteDb, 'rt-8000010');
    assert_eq('ready', $row['lite_status'], 'worker: the record is ready');
    $copy = lite_probe("$movie/Worker.lite.mp4");
    assert_eq(['h264', 'aac'], [$copy['video']['codec_name'] ?? '', $copy['audio'][0]['codec_name'] ?? ''], 'worker: the copy is H.264 + AAC');
    assert_eq([], glob($liteTmp . '/*'), 'worker: no temporary file is left');
    [$code, $status] = call('GET', '/api/lite/status', null, TOKEN);
    assert_eq(['smokepc', 0, null], [$status['worker']['name'], $status['queue_length'], $status['current']], 'worker: seen by the site, queue empty');
} else {
    echo "skip: real worker run (python3 with tomllib not available)\n";
}
