<?php
declare(strict_types=1);

function audio_version(array $row): string
{
    return hash('sha256', serialize([$row['file'], $row['status'], $row['transcript']]));
}

function audio_recording(int $id, string $version, bool $lock = false): array
{
    $st = db()->prepare('SELECT * FROM recordings WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row || !hash_equals(audio_version($row), $version)) {
        throw new DomainException('Recording changed');
    }
    return $row;
}

function audio_path(string $file): string
{
    $root = realpath(UPLOAD_DIR);
    $path = $root . '/' . $file;
    if (!$root || realpath($path) !== $path || !is_file($path)) {
        throw new RuntimeException('Invalid recording path', 404);
    }
    return $path;
}

function audio_run(string $input, array $options): string
{
    if (!function_exists('proc_open') || !is_executable('/usr/bin/ffmpeg')) {
        throw new RuntimeException('FFmpeg unavailable', 503);
    }
    $command = ['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-n', '-threads', '1',
        '-filter_complex_threads', '1', '-protocol_whitelist', 'file', '-i', $input, ...$options];
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['redirect', 1],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch FFmpeg', 503);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('FFmpeg: ' . substr(trim($output), -800));
    }
    return $output;
}

// Match the decoded playback timeline even when Ogg container timestamps have an offset.
function audio_duration(string $path): float
{
    $progress = audio_run($path, ['-map', '0:a:0', '-af', 'asetpts=N/SR/TB',
        '-progress', 'pipe:1', '-f', 'null', '-']);
    if (!preg_match_all('/^out_time_us=(\d+)/m', $progress, $matches)) {
        throw new RuntimeException('Missing audio duration');
    }
    $duration = (float)end($matches[1]) / 1000000;
    if ($duration <= 0) throw new RuntimeException('Invalid duration');
    return $duration;
}

function audio_filter(float $start, float $end, float $duration, string $mode, int $pauseMs = 0): string
{
    if ($mode === 'pause') {
        if ($start == 0) return "[0:a:0]adelay={$pauseMs}:all=1[out]";
        if ($start >= $duration) return "[0:a:0]apad=pad_dur={$pauseMs}ms[out]";
    }
    $ranges = $mode === 'keep' ? [[$start, $end]] : [[0, $start], [$end, $duration]];
    $parts = [];
    foreach ($ranges as [$from, $to]) {
        if ($to <= $from) continue;
        $parts[] = sprintf('atrim=start=%.6F:end=%.6F,asetpts=N/SR/TB', $from, $to);
    }
    if ($mode === 'pause') $parts[1] .= ",adelay={$pauseMs}:all=1";
    if (count($parts) === 1) return '[0:a:0]' . $parts[0] . '[out]';
    return '[0:a:0]asplit=2[first][last];[first]' . $parts[0] . '[a];[last]' . $parts[1]
        . '[b];[a][b]concat=n=2:v=0:a=1[out]';
}

function audio_cleanup(string $file): void
{
    // Only remove an unreferenced file after the database commit.
    try {
        if (db_val('SELECT 1 FROM recordings WHERE file=? LIMIT 1', [$file])) return;
        if (!unlink(audio_path($file))) throw new RuntimeException('Could not remove audio');
    } catch (Throwable $error) {
        error_log('Audio cleanup: ' . $error->getMessage() . ' ' . $file);
    }
}

function audio_delete(int $id, string $version): void
{
    $file = queue_locked(function () use ($id, $version) {
        $row = audio_recording($id, $version, true);
        if ($row['status'] !== 'rejected') throw new DomainException('Only rejected recordings can be deleted');
        // Rejection has already removed this take from the phrase quota.
        db()->prepare('DELETE FROM recordings WHERE id=?')->execute([$id]);
        return $row['file'];
    });
    audio_cleanup($file);
}

function audio_trim(int $id, string $version, float $start, float $end, string $mode, int $gainDb = 0, int $pauseMs = 0): array
{
    $row = audio_recording($id, $version);
    $input = audio_path($row['file']);
    $duration = audio_duration($input);
    if ($gainDb < 0 || $gainDb > 24 || !in_array($mode, ['keep', 'remove', 'pause'], true) || !is_finite($start) || !is_finite($end)
        || $start < 0 || $end > $duration + 0.05) {
        throw new InvalidArgumentException('Invalid interval');
    }
    if ($mode === 'pause') {
        if ($pauseMs < 10 || $pauseMs > 5000 || $start > round($duration, 3)) {
            throw new InvalidArgumentException('Invalid pause');
        }
        if ($start >= round($duration, 3)) $start = $duration;
        $end = $start;
        $expected = $duration + $pauseMs / 1000;
    } else {
        if ($end >= round($duration, 3)) $end = $duration;
        $selected = $end - $start;
        $expected = $mode === 'remove' ? $duration - $selected : $selected;
        if ($selected <= 0 || $expected < 0.0499 || ($expected >= $duration && $gainDb === 0)) {
            throw new InvalidArgumentException('Invalid interval');
        }
    }
    $directory = dirname($input);
    if (!is_writable($directory)) $directory = realpath(UPLOAD_DIR);
    if (!$directory || !is_writable($directory)) {
        throw new RuntimeException('Recording directory is read-only', 507);
    }
    $name = $row['phrase_id'] . '_' . bin2hex(random_bytes(12)) . '.ogg';
    $output = $directory . '/' . $name;
    $file = substr($output, strlen(realpath(UPLOAD_DIR)) + 1);
    try {
        $filter = audio_filter($start, $end, $duration, $mode, $pauseMs);
        $outputLabel = '[out]';
        if ($gainDb > 0) {
            $filter .= ";[out]volume={$gainDb}dB,alimiter=limit=0.89:level=0:latency=1[boosted]";
            $outputLabel = '[boosted]';
        }
        audio_run($input, ['-filter_complex', $filter, '-map', $outputLabel, '-map_metadata', '-1',
            '-c:a', 'libopus', '-b:a', '96k', '-threads', '1', $output]);
        $seconds = audio_duration($output);
        if (abs($seconds - $expected) > 0.05) throw new RuntimeException('Incomplete output');
        queue_locked(function () use ($id, $version, $file, $seconds) {
            audio_recording($id, $version, true);
            db()->prepare("UPDATE recordings SET file=?, duration=?, format='ogg' WHERE id=?")
                ->execute([$file, $seconds, $id]);
        });
    } catch (Throwable $error) {
        if (is_file($output)) audio_cleanup($file);
        throw $error;
    }
    audio_cleanup($row['file']);
    $row['file'] = $file;
    return ['file' => $file, 'duration' => $seconds, 'version' => audio_version($row)];
}
