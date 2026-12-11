<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** Local, bounded extraction of a single contact sheet. No uploads, audio, or persistent frames. */
final class SmartiVideoSampler
{
    public const MAX_INPUT_BYTES = 20 * 1024 * 1024;
    public const MAX_DURATION = 120.0;
    public const MAX_SHEET_BYTES = 512 * 1024;
    private const MAX_PIXELS = 8294400;
    private const TILE = 720;
    private const LABEL = 24;
    private const MAX_SECONDS = 6.0;
    private const FORMATS = 'mov,matroska,webm';

    public static function sample(string $path, string $mime): ?array
    {
        if (!in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-matroska', 'video/3gpp'], true)
            || !function_exists('proc_open') || !function_exists('imagecreatetruecolor') || !function_exists('posix_geteuid')) {
            return null;
        }
        foreach (['/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/usr/bin/timeout', '/usr/bin/prlimit'] as $binary) {
            if (!is_executable($binary)) return null;
        }
        if (is_link($path) || !is_file($path) || !is_readable($path)) return null;
        $path = realpath($path);
        if ($path === false || ($size = filesize($path)) === false || $size <= 0 || $size > self::MAX_INPUT_BYTES) return null;

        // All FPM/resque workers run as the same user. Never queue another decoder behind an active one.
        // Refuse a pre-existing directory not private to this effective UID (including symlinks).
        $uid = posix_geteuid();
        $base = sys_get_temp_dir() . '/smarti-video-' . $uid;
        if (!is_dir($base) && !@mkdir($base, 0700)) return null;
        $stat = @lstat($base);
        if (!$stat || ($stat['mode'] & 0170777) !== 0040700 || $stat['uid'] !== $uid) return null;
        $lock = @fopen($base . '/lock', 'c');
        if (!$lock) return null;
        if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return null; }
        $frames = [];
        $sheet = null;
        $deadline = hrtime(true) + (int)(self::MAX_SECONDS * 1e9);
        try {
            $inputOptions = ['-max_alloc', '67108864', '-protocol_whitelist', 'file', '-format_whitelist', self::FORMATS,
                '-probesize', '2000000', '-analyzeduration', '1000000'];
            $probe = self::run(array_merge(['/usr/bin/ffprobe', '-v', 'error'], $inputOptions, [
                '-threads', '1', '-max_pixels', (string)self::MAX_PIXELS,
                '-select_streams', 'v:0', '-show_entries', 'stream=width,height,duration:stream_disposition=attached_pic:format=duration',
                '-of', 'json', '-i', $path,
            ]), $deadline, 1.5, 65536);
            if ($probe === null) return null;
            $info = json_decode($probe, true);
            $stream = $info['streams'][0] ?? [];
            $width = (int)($stream['width'] ?? 0);
            $height = (int)($stream['height'] ?? 0);
            $duration = (float)($info['format']['duration'] ?? 0);
            $streamDuration = (float)($stream['duration'] ?? 0);
            if ($width <= 0 || $height <= 0 || $width > 4096 || $height > 4096 || $width * $height > self::MAX_PIXELS
                || !empty($stream['disposition']['attached_pic']) || !is_finite($duration) || $duration <= 0 || $duration > self::MAX_DURATION) return null;
            if (is_finite($streamDuration) && $streamDuration > 0) $duration = min($duration, $streamDuration);

            $digests = [];
            foreach ([0.0, 0.25, 0.55, 0.85] as $fraction) {
                if (hrtime(true) >= $deadline) break;
                $time = $duration * $fraction;
                // Seek before decoding; each invocation has a wall, CPU, address space and output-byte limit.
                $bytes = self::run(array_merge(['/usr/bin/ffmpeg', '-v', 'error', '-nostdin', '-filter_threads', '1'], $inputOptions, [
                    '-ss', sprintf('%.3F', $time), '-threads', '1', '-max_pixels', (string)self::MAX_PIXELS, '-i', $path,
                    '-map', '0:v:0', '-an', '-sn', '-dn', '-frames:v', '1',
                    '-vf', 'scale=720:720:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1',
                    '-threads', '1', '-c:v', 'mjpeg', '-q:v', '4', '-f', 'image2pipe', 'pipe:1',
                ]), $deadline, 1.5, self::MAX_SHEET_BYTES);
                if ($bytes === null) continue;
                $digest = hash('sha256', $bytes);
                if (isset($digests[$digest])) continue;
                $dimensions = @getimagesizefromstring($bytes);
                if (!$dimensions || $dimensions[0] > self::TILE || $dimensions[1] > self::TILE || $dimensions[2] !== IMAGETYPE_JPEG) continue;
                $frame = @imagecreatefromstring($bytes);
                if (!$frame) continue;
                $digests[$digest] = true;
                $frames[] = ['image' => $frame, 'time' => $time];
            }
            if (!$frames) return null;
            $cols = min(2, count($frames));
            $rows = (int)ceil(count($frames) / $cols);
            $sheet = imagecreatetruecolor($cols * self::TILE, $rows * (self::TILE + self::LABEL));
            if (!$sheet) return null;
            $bg = imagecolorallocate($sheet, 18, 18, 18);
            $fg = imagecolorallocate($sheet, 255, 255, 255);
            imagefill($sheet, 0, 0, $bg);
            foreach ($frames as $i => $item) {
                $frame = $item['image'];
                $x = ($i % $cols) * self::TILE;
                $y = intdiv($i, $cols) * (self::TILE + self::LABEL);
                $w = imagesx($frame); $h = imagesy($frame);
                imagestring($sheet, 4, $x + 8, $y + 4, sprintf('Frame %d ~%.1F s', $i + 1, $item['time']), $fg);
                imagecopy($sheet, $frame, $x + intdiv(self::TILE - $w, 2), $y + self::LABEL + intdiv(self::TILE - $h, 2), 0, 0, $w, $h);
            }
            foreach ([75, 55, 35] as $quality) {
                ob_start();
                try { $ok = imagejpeg($sheet, null, $quality); $jpeg = (string)ob_get_contents(); }
                finally { ob_end_clean(); }
                if ($ok && $jpeg !== '' && strlen($jpeg) <= self::MAX_SHEET_BYTES) {
                    return ['jpeg' => $jpeg, 'frames' => count($frames)];
                }
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        } finally {
            // Frames, probe JSON and the contact sheet exist only in process memory.
            if ($sheet instanceof \GdImage) imagedestroy($sheet);
            foreach ($frames as $item) imagedestroy($item['image']);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function run(array $args, int $deadline, float $cap, int $maxBytes): ?string
    {
        $remaining = min($cap, ($deadline - hrtime(true)) / 1e9);
        if ($remaining < 0.1) return null;
        // Array argv, no shell; file protocol only. Suppress untrusted parser diagnostics and metadata.
        $argv = array_merge(['/usr/bin/timeout', '--signal=KILL', sprintf('%.3Fs', $remaining), '/usr/bin/prlimit',
            '--as=805306368', '--cpu=2', '--nofile=64', '--fsize=' . $maxBytes, '--'], $args);
        $pipes = [];
        $process = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) return null;
        // The child is killed at the deadline even if it never writes or never closes stdout.
        // Read at most cap + 1 and close the pipe immediately on overflow (no frame files on disk).
        try { $bytes = stream_get_contents($pipes[1], $maxBytes + 1); }
        finally { fclose($pipes[1]); $code = proc_close($process); }
        return $code === 0 && is_string($bytes) && $bytes !== '' && strlen($bytes) <= $maxBytes ? $bytes : null;
    }
}
