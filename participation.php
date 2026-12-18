<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/vk_api.php';

function speaker_progress(int $id): array
{
    $midnight = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
    $st = db()->prepare('SELECT COUNT(*) AS total,
        COUNT(CASE WHEN created_at >= FROM_UNIXTIME(?) THEN 1 END) AS today
        FROM recordings WHERE speaker_id=?');
    $st->execute([$midnight->getTimestamp(), $id]);
    return $st->fetch();
}

function participation_send(int $peer, string $text, string $key): array
{
    $randomId = 1 + hexdec(substr(hash('sha256', $peer . ':' . $key), 0, 7));
    return vk_call('messages.send', ['user_id' => $peer, 'message' => $text, 'random_id' => $randomId]);
}

function speaker_rating(int $id): string
{
    $rows = db()->query("SELECT speaker_id, COUNT(*) AS total FROM recordings
        WHERE status='approved' GROUP BY speaker_id ORDER BY total DESC, speaker_id")->fetchAll();
    $lines = ['Рейтинг · Лӧсялана аудиоюӧръяс'];
    $previous = null;
    $personal = 'Тэнад лӧсялана аудиоюӧръяс абуӧсь на.';
    foreach ($rows as $index => $row) {
        $total = (int)$row['total'];
        if ($total !== $previous) $rank = $index + 1;
        $previous = $total;
        $mine = (int)$row['speaker_id'] === $id;
        if ($mine) $personal = "Тэнад местаыд: $rank · $total";
        if ($index < 10) $lines[] = "$rank. $total" . ($mine ? ' (тэ)' : '');
    }
    return implode("\n", $lines) . "\n\n" . $personal;
}

function participation_command(array $s, string $text): bool
{
    $id = (int)$s['id'];
    $peer = (int)$s['vk_id'];
    $parts = preg_split('/\s+/u', trim($text), 2);
    $arg = $parts[1] ?? '';
    $inSettings = $s['state'] === 'settings';
    if ($text === 'Прогресс' || $text === '/progress') {
        $p = speaker_progress($id);
        $reply = "Талун кежлӧ прогрессыд:\nТалун гижин: {$p['today']} Ставыс: {$p['total']}";
    } elseif (in_array($text, ['Рейтинг', '/rating'], true)) {
        $reply = speaker_rating($id);
    } elseif (in_array($text, ['Меню', '/menu', '/settings', 'Ладмӧдӧм'], true)) {
        $inSettings = true;
        speaker_update($id, ['state' => 'settings']);
        $reply = "Быд вежонся казьтӧд: " . ($s['weekly_enabled'] ? 'ӧзтӧма' : 'кусӧдӧма')
            . ". /weekly off — кусӧдны, /weekly on — ӧзтыны.";
    } elseif ($parts[0] === '/weekly') {
        if (in_array($arg, ['on','off'], true)) {
            speaker_update($id, ['weekly_enabled' => (int)($arg === 'on')]);
            $reply = $arg === 'on' ? 'Казьтышта вежонын ӧтчыд.' : 'Казьтыштӧмъяс кусӧдӧма.';
        } else {
            $reply = '/weekly on — казьтыштны вежонын ӧтчыд. /weekly off — кусӧдны.';
        }
    } else {
        return false;
    }
    vk_send($peer, $reply, $inSettings ? settings_keyboard() : active_keyboard($peer));
    return true;
}
