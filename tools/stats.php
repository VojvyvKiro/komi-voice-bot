<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../db.php';

$rows = db()->query(<<<'SQL'
    SELECT COUNT(*) AS recordings,
           COUNT(DISTINCT phrase_id) AS phrases,
           SUM(duration) AS seconds,
           COUNT(*) - COUNT(duration) AS missing,
           SUM(status = 'approved') AS approved,
           COUNT(DISTINCT CASE WHEN status = 'approved' THEN phrase_id END) AS approved_phrases,
           SUM(CASE WHEN status = 'approved' THEN duration END) AS approved_seconds,
           SUM(status = 'approved' AND duration IS NULL) AS approved_missing
    FROM recordings
    GROUP BY speaker_id
    SQL)->fetchAll();

function distribution(array $counts, string $label): void
{
    $bins = [0, 0, 0, 0];
    foreach ($counts as $count) {
        $index = match (true) {
            $count < 10 => 0,
            $count <= 50 => 1,
            $count <= 100 => 2,
            default => 3,
        };
        $bins[$index]++;
    }
    rsort($counts, SORT_NUMERIC);
    echo "$label на человека (число дикторов)\n";
    printf("1–9: %d, 10–50: %d, 51–100: %d, 101+: %d\n", ...$bins);
    echo 'Топ-10: ', implode(', ', array_slice($counts, 0, 10)) ?: '—', "\n";
}

function report(array $rows, string $title, string $prefix, string $countKey): void
{
    $counts = array_column($rows, $countKey);
    $seconds = (int)round(array_sum(array_column($rows, $prefix . 'seconds')));
    printf("\n%s\nЗаписей: %d. Дикторов: %d.\n", $title, array_sum($counts), count($counts));
    printf("Длительность: %d ч %02d мин %02d с\n", intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    $missing = array_sum(array_column($rows, $prefix . 'missing'));
    if ($missing > 0) {
        echo "Без данных о длительности: $missing\n";
    }
    $phrases = array_column($rows, $prefix . 'phrases');
    distribution($phrases, 'Разных предложений');
    if (array_sum($phrases) !== array_sum($counts)) {
        distribution($counts, 'Записей с повторами');
    }
}

report($rows, 'Все записи, включая отклонённые и ожидающие проверки', '', 'recordings');
$approved = array_filter($rows, static fn(array $row): bool => $row['approved'] > 0);
report($approved, 'Только одобренные', 'approved_', 'approved');
