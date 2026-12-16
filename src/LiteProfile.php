<?php

declare(strict_types=1);

/**
 * Lite copies: what a source file needs and how to make it.
 *
 * A lite copy is one MP4 that plays everywhere: H.264 High 8-bit, at
 * most 1080p, one stereo AAC track, `+faststart`. This class holds the
 * rules only — probing a file, choosing one of the three paths, building
 * the ffmpeg arguments, checking a finished copy. It keeps no state and
 * never touches the database; the queue lives in MediaWatchLiteQueue.
 *
 * The ffmpeg arguments are built here and nowhere else: the remote
 * worker, the server's own encoder and the stream-copy runner all run
 * exactly what this class returns, so the profile changes in one place.
 */
final class MediaWatchLiteProfile
{
    public const SUFFIX = '.lite.mp4';

    /** 8-bit 4:2:0. `yuvj420p` is the same layout with full-range levels. */
    private const PIX_FMT_8BIT = ['yuv420p', 'yuvj420p'];

    private const HDR_TRANSFERS = ['smpte2084', 'arib-std-b67'];

    private const INTERLACED_ORDERS = ['tt', 'bb', 'tb', 'bt'];

    /** HDR → SDR chain that was run on both the media host and the worker. */
    private const TONEMAP_CHAIN =
        'zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,'
        . 'tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p';

    /** @param array<string,mixed> $config */
    public function __construct(private array $config) {}

    public static function isLiteCopy(string $path): bool
    {
        return str_ends_with(strtolower($path), self::SUFFIX);
    }

    /**
     * First `$max` characters of a UTF-8 string. The mbstring extension
     * is not a requirement of this app, so no mb_substr().
     */
    public static function clip(string $text, int $max): string
    {
        return preg_match('/^.{0,' . $max . '}/us', $text, $m) === 1 ? $m[0] : substr($text, 0, $max);
    }

    /** `<dir>/<name without extension>.lite.mp4`, next to the original. */
    public static function litePathFor(string $sourcePath): string
    {
        $info = pathinfo($sourcePath);
        return ($info['dirname'] ?? '.') . DIRECTORY_SEPARATOR . ($info['filename'] ?? 'video') . self::SUFFIX;
    }

    /**
     * Everything the rules need to know about a file. `video` is null
     * when ffprobe finds no real video stream (cover art does not count).
     *
     * @return array{
     *   format:string, duration:float, size:int, bit_rate:int,
     *   video:?array{index:int,codec:string,pix_fmt:string,width:int,height:int,
     *     interlaced:bool,hdr:bool,transfer:string,bit_rate:int,fps:float,dv_profile:int},
     *   audio:list<array{index:int,codec:string,channels:int,language:string,
     *     default:bool,sample_rate:int,bit_rate:int}>
     * }
     */
    public function probe(string $path): array
    {
        $blank = ['format' => '', 'duration' => 0.0, 'size' => 0, 'bit_rate' => 0, 'video' => null, 'audio' => []];
        $cmd = sprintf(
            '%s -v error -of json -show_format -show_streams %s 2>/dev/null',
            escapeshellarg((string) ($this->config['ffprobe_bin'] ?? 'ffprobe')),
            escapeshellarg($path)
        );
        $output = @shell_exec($cmd);
        $decoded = is_string($output) ? json_decode($output, true) : null;
        if (!is_array($decoded)) {
            return $blank;
        }

        $format = is_array($decoded['format'] ?? null) ? $decoded['format'] : [];
        $duration = (float) ($format['duration'] ?? 0);
        $size = (int) ($format['size'] ?? 0);
        $overall = (int) ($format['bit_rate'] ?? 0);
        if ($overall === 0 && $duration > 0 && $size > 0) {
            $overall = (int) round($size * 8 / $duration);
        }

        $video = null;
        $audio = [];
        foreach (($decoded['streams'] ?? []) as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = (string) ($stream['codec_type'] ?? '');
            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
            if ($type === 'video' && $video === null && empty($disposition['attached_pic'])) {
                $video = $this->describeVideo($stream);
            } elseif ($type === 'audio') {
                $tags = array_change_key_case(is_array($stream['tags'] ?? null) ? $stream['tags'] : []);
                $audio[] = [
                    'index' => (int) ($stream['index'] ?? 0),
                    'codec' => strtolower((string) ($stream['codec_name'] ?? '')),
                    'channels' => (int) ($stream['channels'] ?? 0),
                    'language' => strtolower((string) ($tags['language'] ?? '')),
                    'default' => !empty($disposition['default']),
                    'sample_rate' => (int) ($stream['sample_rate'] ?? 0),
                    'bit_rate' => self::streamBitRate($stream),
                ];
            }
        }

        // Matroska often has no per-stream bitrate. Then the video gets
        // what is left of the overall bitrate after the audio tracks whose
        // bitrate is known — an overestimate, so a borderline file is
        // encoded rather than wrongly called light.
        if ($video !== null && $video['bit_rate'] === 0 && $overall > 0) {
            $audioSum = array_sum(array_column($audio, 'bit_rate'));
            $video['bit_rate'] = max(0, $overall - $audioSum);
        }

        return [
            'format' => strtolower((string) ($format['format_name'] ?? '')),
            'duration' => $duration,
            'size' => $size,
            'bit_rate' => $overall,
            'video' => $video,
            'audio' => $audio,
        ];
    }

    /**
     * Choose the path for a probed file.
     *
     * - `not_needed` — the original already is what a lite copy would be;
     * - `pending` + mode `remux` — the video is fine, only the container
     *   or the audio is in the way: stream-copy the video, re-encode audio;
     * - `pending` + mode `encode` — full encode, goes to the queue;
     * - `failed` — nothing sensible can be produced.
     *
     * @param array<string,mixed> $probe as returned by probe()
     * @return array{status:string,mode:string,error:string}
     */
    public function classify(array $probe): array
    {
        $video = $probe['video'] ?? null;
        if (!is_array($video)) {
            return [
                'status' => 'failed',
                'mode' => '',
                'error' => 'no_video: ffprobe could not identify a video stream',
            ];
        }
        if ($video['dv_profile'] === 5) {
            return [
                'status' => 'failed',
                'mode' => '',
                'error' => 'dv5: Dolby Vision profile 5 has no HDR10 base layer, its colours cannot be converted',
            ];
        }

        if (!$this->videoIsLight($video) || !empty($this->config['lite_encode_all']) && !$this->originalFits($probe)) {
            return ['status' => 'pending', 'mode' => 'encode', 'error' => ''];
        }
        if ($this->originalFits($probe)) {
            return ['status' => 'not_needed', 'mode' => '', 'error' => ''];
        }
        return ['status' => 'pending', 'mode' => 'remux', 'error' => ''];
    }

    /**
     * The audio track a lite copy carries: the first Russian one, else
     * the default one, else the first. Null when the file has no audio.
     *
     * @param array<string,mixed> $probe
     * @return ?array{index:int,codec:string,channels:int,language:string,default:bool,sample_rate:int,bit_rate:int}
     */
    public function pickAudio(array $probe): ?array
    {
        $tracks = $probe['audio'] ?? [];
        if ($tracks === []) {
            return null;
        }
        foreach ($tracks as $track) {
            if (in_array($track['language'], ['rus', 'ru'], true)) {
                return $track;
            }
        }
        foreach ($tracks as $track) {
            if ($track['default']) {
                return $track;
            }
        }
        return $tracks[0];
    }

    /**
     * Frame size of the copy: the source fitted into the 16:9 box of the
     * configured height (portrait sources into the same box turned on its
     * side), never enlarged, both sides even.
     *
     * @return array{0:int,1:int}
     */
    public function targetSize(int $width, int $height): array
    {
        if ($width <= 0 || $height <= 0) {
            return [$width, $height];
        }
        [$boxW, $boxH] = $this->box($width, $height);
        $scale = min(1.0, $boxW / $width, $boxH / $height);
        $even = static fn(float $v): int => max(2, (int) (floor($v / 2 + 0.0001) * 2));
        return [$even($width * $scale), $even($height * $scale)];
    }

    /**
     * ffmpeg arguments for a full encode, without the program name, with
     * the placeholders `{in}` and `{out}`.
     *
     * @param array<string,mixed> $probe
     * @return list<string>
     */
    public function encodeArgs(array $probe): array
    {
        $video = $probe['video'];
        $maxrate = (int) $this->config['lite_maxrate_kbps'];
        [$targetW, $targetH] = $this->targetSize($video['width'], $video['height']);

        $filters = [];
        if ($video['interlaced']) {
            $filters[] = 'yadif';
        }
        // Scale before tone mapping: the float RGB stage then works on a
        // quarter of the pixels of a 4K source.
        if ($targetW !== $video['width'] || $targetH !== $video['height']) {
            $filters[] = sprintf('scale=%d:%d:flags=bicubic', $targetW, $targetH);
        }
        if ($video['hdr']) {
            $filters[] = self::TONEMAP_CHAIN;
        }

        $args = ['-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', '{in}'];
        $args = array_merge($args, $this->mapArgs($probe));
        if ($filters !== []) {
            array_push($args, '-vf', implode(',', $filters));
        }
        array_push(
            $args,
            '-c:v', 'libx264',
            '-preset', (string) $this->config['lite_preset'],
            '-crf', (string) (int) $this->config['lite_crf'],
            '-maxrate', $maxrate . 'k',
            '-bufsize', ($maxrate * 2) . 'k',
            '-profile:v', 'high',
            // 4.1 covers 1080p up to 30 frames a second; faster sources
            // need 4.2 or players may refuse the stream.
            '-level', $video['fps'] > 30.5 && $targetW * $targetH > 1280 * 720 ? '4.2' : '4.1',
            '-pix_fmt', 'yuv420p',
        );
        if ($video['hdr']) {
            array_push($args, '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709');
        }
        return array_merge($args, $this->audioArgs($probe), $this->tailArgs());
    }

    /**
     * ffmpeg arguments for the fast copy: video stream copied, audio
     * re-encoded to stereo AAC.
     *
     * @param array<string,mixed> $probe
     * @return list<string>
     */
    public function remuxArgs(array $probe): array
    {
        $args = ['-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', '{in}'];
        $args = array_merge($args, $this->mapArgs($probe), ['-c:v', 'copy']);
        return array_merge($args, $this->audioArgs($probe), $this->tailArgs());
    }

    /**
     * Check a finished copy against its source. Returns '' when the copy
     * is acceptable, otherwise a one-line reason.
     *
     * @param array<string,mixed> $sourceProbe
     */
    public function verify(array $sourceProbe, string $copyPath): string
    {
        if (!is_file($copyPath) || filesize($copyPath) === 0) {
            return 'the output file is missing or empty';
        }
        $copy = $this->probe($copyPath);
        $video = $copy['video'];
        if ($video === null) {
            return 'the output has no video stream';
        }
        if (!str_contains($copy['format'], 'mp4')) {
            return sprintf('the output container is "%s", not mp4', $copy['format']);
        }
        if ($video['codec'] !== 'h264') {
            return sprintf('the output video codec is "%s", not h264', $video['codec']);
        }
        if (!in_array($video['pix_fmt'], self::PIX_FMT_8BIT, true)) {
            return sprintf('the output pixel format is "%s", not yuv420p', $video['pix_fmt']);
        }
        if ($this->pickAudio($sourceProbe) !== null) {
            $audio = $copy['audio'];
            if (count($audio) !== 1 || $audio[0]['codec'] !== 'aac' || $audio[0]['channels'] !== 2) {
                return 'the output must carry exactly one stereo AAC track';
            }
        }
        $delta = abs($copy['duration'] - (float) $sourceProbe['duration']);
        if ($delta >= 2.0) {
            return sprintf(
                'the output lasts %.1f s, the source %.1f s',
                $copy['duration'],
                (float) $sourceProbe['duration']
            );
        }
        return '';
    }

    /** @param array<string,mixed> $stream */
    private function describeVideo(array $stream): array
    {
        $width = (int) ($stream['width'] ?? 0);
        $height = (int) ($stream['height'] ?? 0);
        $dvProfile = 0;
        foreach (($stream['side_data_list'] ?? []) as $side) {
            if (!is_array($side)) {
                continue;
            }
            if (isset($side['dv_profile'])) {
                $dvProfile = (int) $side['dv_profile'];
            }
            // ffmpeg applies the display matrix while decoding, so a clip
            // shot sideways reaches the filters already turned.
            if (isset($side['rotation']) && abs((int) $side['rotation']) % 180 === 90) {
                [$width, $height] = [$height, $width];
            }
        }
        $transfer = strtolower((string) ($stream['color_transfer'] ?? ''));
        return [
            'index' => (int) ($stream['index'] ?? 0),
            'codec' => strtolower((string) ($stream['codec_name'] ?? '')),
            'pix_fmt' => strtolower((string) ($stream['pix_fmt'] ?? '')),
            'width' => $width,
            'height' => $height,
            'interlaced' => in_array(strtolower((string) ($stream['field_order'] ?? '')), self::INTERLACED_ORDERS, true),
            'hdr' => in_array($transfer, self::HDR_TRANSFERS, true),
            'transfer' => $transfer,
            'bit_rate' => self::streamBitRate($stream),
            'fps' => self::ratio((string) ($stream['avg_frame_rate'] ?? '')),
            'dv_profile' => $dvProfile,
        ];
    }

    /** H.264, 8-bit, progressive, inside the box, at or under the bitrate limit. */
    private function videoIsLight(array $video): bool
    {
        if ($video['codec'] !== 'h264' || !in_array($video['pix_fmt'], self::PIX_FMT_8BIT, true)) {
            return false;
        }
        if ($video['interlaced'] || $video['hdr']) {
            return false;
        }
        [$boxW, $boxH] = $this->box($video['width'], $video['height']);
        if ($video['width'] <= 0 || $video['width'] > $boxW || $video['height'] > $boxH) {
            return false;
        }
        // Unknown bitrate (no duration, no size) is not "light".
        $limit = (int) $this->config['lite_light_kbps'] * 1000;
        return $video['bit_rate'] > 0 && $video['bit_rate'] <= $limit;
    }

    /**
     * The original can be played as it is: light video in an MP4-family
     * container, and the track a copy would carry is the first one and
     * already AAC with at most two channels.
     *
     * @param array<string,mixed> $probe
     */
    private function originalFits(array $probe): bool
    {
        if (!$this->videoIsLight($probe['video']) || !str_contains((string) $probe['format'], 'mp4')) {
            return false;
        }
        $picked = $this->pickAudio($probe);
        if ($picked === null) {
            return true;
        }
        return $picked['index'] === $probe['audio'][0]['index']
            && $picked['codec'] === 'aac'
            && $picked['channels'] >= 1
            && $picked['channels'] <= 2;
    }

    /** @return array{0:int,1:int} */
    private function box(int $width, int $height): array
    {
        $short = max(2, (int) $this->config['lite_height']);
        $long = (int) (round($short * 16 / 9 / 2) * 2);
        return $height > $width ? [$short, $long] : [$long, $short];
    }

    /**
     * @param array<string,mixed> $probe
     * @return list<string>
     */
    private function mapArgs(array $probe): array
    {
        $args = ['-map', '0:' . $probe['video']['index']];
        $audio = $this->pickAudio($probe);
        if ($audio !== null) {
            array_push($args, '-map', '0:' . $audio['index']);
        }
        // No subtitles, data streams, chapters or source tags: players
        // trip over them and the copy does not need any.
        array_push($args, '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1');
        return $args;
    }

    /**
     * Always stereo AAC: browsers play 5.1 AAC silent.
     *
     * @param array<string,mixed> $probe
     * @return list<string>
     */
    private function audioArgs(array $probe): array
    {
        $audio = $this->pickAudio($probe);
        if ($audio === null) {
            return ['-an'];
        }
        $args = ['-c:a', 'aac', '-b:a', '192k', '-ac', '2'];
        if ($audio['sample_rate'] > 48000) {
            array_push($args, '-ar', '48000');
        }
        if (preg_match('/^[a-z]{2,3}$/', $audio['language']) === 1) {
            array_push($args, '-metadata:s:a:0', 'language=' . $audio['language']);
        }
        return $args;
    }

    /** @return list<string> */
    private function tailArgs(): array
    {
        return ['-movflags', '+faststart', '-progress', 'pipe:1', '-nostats', '-f', 'mp4', '{out}'];
    }

    /** @param array<string,mixed> $stream */
    private static function streamBitRate(array $stream): int
    {
        $rate = (int) ($stream['bit_rate'] ?? 0);
        if ($rate > 0) {
            return $rate;
        }
        // mkvmerge statistics tags: BPS, BPS-eng, …
        foreach ((is_array($stream['tags'] ?? null) ? $stream['tags'] : []) as $key => $value) {
            if (stripos((string) $key, 'BPS') === 0 && is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }
        return 0;
    }

    private static function ratio(string $value): float
    {
        if (preg_match('#^(\d+)/(\d+)$#', $value, $m) === 1 && (int) $m[2] > 0) {
            return (int) $m[1] / (int) $m[2];
        }
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
