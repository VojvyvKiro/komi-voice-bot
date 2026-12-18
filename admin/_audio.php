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
        throw new RuntimeException('Invalid recording path');
    }
    return $path;
}

function audio_run(array $command): string
{
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch audio tool');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) throw new RuntimeException('Audio conversion failed');
    return trim($output);
}

function audio_duration(string $path): float
{
    $duration = (float)audio_run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file',
        '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', $path]);
    if (!is_finite($duration) || $duration <= 0) throw new RuntimeException('Invalid duration');
    return $duration;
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

function audio_trim(int $id, string $version, float $start, float $end): array
{
    $row = audio_recording($id, $version);
    $input = audio_path($row['file']);
    $duration = audio_duration($input);
    if (!is_finite($start) || !is_finite($end) || $start < 0 || $end - $start < 0.05
        || $end > $duration + 0.05 || ($start == 0 && $end >= $duration - 0.01)) {
        throw new InvalidArgumentException('Invalid interval');
    }
    $name = $row['phrase_id'] . '_' . bin2hex(random_bytes(12)) . '.ogg';
    $file = dirname($row['file']) === '.' ? $name : dirname($row['file']) . '/' . $name;
    $output = dirname($input) . '/' . $name;
    try {
        audio_run(['ffmpeg', '-nostdin', '-v', 'error', '-xerror', '-n', '-protocol_whitelist', 'file',
            '-i', $input, '-ss', (string)$start, '-t', (string)($end - $start),
            '-map', '0:a:0', '-map_metadata', '-1', '-c:a', 'libopus', '-b:a', '96k', $output]);
        $seconds = audio_duration($output);
        if (abs($seconds - ($end - $start)) > 0.1) throw new RuntimeException('Incomplete output');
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
