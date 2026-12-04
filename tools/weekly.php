<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../participation.php';

$mode = $argv[1] ?? '--preview';
if (!in_array($mode, ['--send', '--scheduled', '--preview'], true)) exit(2);
$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
if ($mode === '--scheduled' && ($now->format('N') !== '7' || (int)$now->format('G') < 18)) exit;
$week = $now->modify('monday this week')->format('Y-m-d');
$eligible = "consent=1 AND weekly_enabled=1 AND (last_weekly IS NULL OR last_weekly < ?)
    AND EXISTS (SELECT 1 FROM recordings r WHERE r.speaker_id=speakers.id)";
$list = db()->prepare("SELECT id,vk_id FROM speakers WHERE $eligible ORDER BY id");
$list->execute([$week]);
$rows = $list->fetchAll();
if ($mode === '--preview') {
    echo 'Получателей на эту неделю: ' . count($rows) . PHP_EOL;
    exit;
}
$failed = 0;
foreach ($rows as $row) {
    $peer = (int)$row['vk_id'];
    $id = (int)$row['id'];
    // Serialize with the callback too, so a completed opt-out takes immediate effect.
    $lock = 'fulab_user_' . substr(hash('sha256', DB_NAME . ':' . $peer), 0, 32);
    if ((int)db_val('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) { $failed++; continue; }
    try {
        if (!db_val("SELECT 1 FROM speakers WHERE id=? AND $eligible", [$id,$week])) continue;
        $p = speaker_progress($id);
        $intro = (int)$now->format('W') % 2
            ? 'Чолӧм! Аттьӧ, мый отсалан чукӧртны коми сёрни.'
            : 'Бур лун! Тэнад гижӧмъяс отсалӧны велӧдны компьютерӧс гӧгӧрвоны коми сёрни.';
        $text = $intro . "\n\n" . progress_text($p)
            . "\n\nКӧсъян кӧ лыддьыны нӧшта, гиж /start. Тэнад места рейтингын: /rank."
            . "\nКазьтыштӧмъяс кусӧдны: /weekly off.";
        $result = participation_send($peer, $text, 'weekly:' . $week);
        if (!empty($result['response'])) {
            speaker_update($id, ['last_weekly' => $week]);
        } elseif ((int)($result['error']['error_code'] ?? 0) === 901) {
            speaker_update($id, ['weekly_enabled' => 0]);
        } else {
            $failed++;
        }
    } finally {
        db_val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
    usleep(400000);
}
if ($failed) fwrite(STDERR, "Не доставлено: $failed. Можно повторить запуск.\n");
exit($failed ? 1 : 0);
