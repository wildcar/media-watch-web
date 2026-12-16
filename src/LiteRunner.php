<?php

declare(strict_types=1);

/**
 * Runs one ffmpeg job on this host and follows its progress.
 *
 * Used by bin/lite-local.php (the server encodes when the worker is away)
 * and bin/lite-remux.php (fast copies). The remote worker has its own
 * implementation of the same loop in worker/lite_worker.py.
 */
final class MediaWatchLiteRunner
{
    /**
     * @param list<string> $command program and arguments, run without a shell
     * @param float $duration length of the source in seconds, for the percentage
     * @param callable(float,float):bool $onTick called every `$tickSeconds`
     *   with (percent, fps); returning false stops ffmpeg
     * @return array{rc:int,aborted:bool,stderr:string}
     */
    public static function run(array $command, float $duration, callable $onTick, int $tickSeconds = 10): array
    {
        $errFile = tempnam(sys_get_temp_dir(), 'lite-ffmpeg-');
        $proc = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', (string) $errFile, 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            @unlink((string) $errFile);
            return ['rc' => -1, 'aborted' => false, 'stderr' => 'cannot start ' . ($command[0] ?? 'ffmpeg')];
        }
        stream_set_blocking($pipes[1], false);

        $percent = 0.0;
        $fps = 0.0;
        $buffer = '';
        $aborted = false;
        $nextTick = microtime(true) + $tickSeconds;
        $rc = -1;

        while (true) {
            $read = [$pipes[1]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                $chunk = fread($pipes[1], 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $buffer .= $chunk;
                    while (($nl = strpos($buffer, "\n")) !== false) {
                        $line = trim(substr($buffer, 0, $nl));
                        $buffer = substr($buffer, $nl + 1);
                        // `out_time_ms` is in microseconds too, despite its name.
                        if (preg_match('/^out_time_(?:us|ms)=(\d+)$/', $line, $m) === 1 && $duration > 0) {
                            $percent = min(100.0, (int) $m[1] / 1_000_000 / $duration * 100);
                        } elseif (preg_match('/^fps=([\d.]+)$/', $line, $m) === 1) {
                            $fps = (float) $m[1];
                        }
                    }
                }
            }

            $status = proc_get_status($proc);
            if (!$status['running']) {
                $rc = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $nextTick) {
                $nextTick = microtime(true) + $tickSeconds;
                if (!$onTick($percent, $fps)) {
                    $aborted = true;
                    proc_terminate($proc, 15);
                    for ($i = 0; $i < 50 && proc_get_status($proc)['running']; $i++) {
                        usleep(100_000);
                    }
                    if (proc_get_status($proc)['running']) {
                        proc_terminate($proc, 9);
                    }
                    break;
                }
            }
        }

        fclose($pipes[1]);
        proc_close($proc);
        $stderr = (string) @file_get_contents((string) $errFile);
        @unlink((string) $errFile);
        return ['rc' => $rc, 'aborted' => $aborted, 'stderr' => self::tail($stderr)];
    }

    /**
     * Replace the `{in}` / `{out}` placeholders of a job's argument list.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public static function fill(array $argv, string $in, string $out): array
    {
        return array_map(
            static fn(string $arg): string => match ($arg) {
                '{in}' => $in,
                '{out}' => $out,
                default => $arg,
            },
            $argv
        );
    }

    /**
     * `nice -n 19 ionice -c 3`, as far as the two programs exist: the
     * media host also runs Plex, Nextcloud and the sites.
     *
     * @return list<string>
     */
    public static function lowPriorityPrefix(): array
    {
        $prefix = [];
        foreach ([['nice', '-n', '19'], ['ionice', '-c', '3']] as $tool) {
            $path = trim((string) @shell_exec('command -v ' . escapeshellarg($tool[0]) . ' 2>/dev/null'));
            if ($path !== '') {
                $prefix = array_merge($prefix, [$path], array_slice($tool, 1));
            }
        }
        return $prefix;
    }

    private static function tail(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn($l) => $l !== ''));
        return implode(' | ', array_slice($lines, -6));
    }
}
