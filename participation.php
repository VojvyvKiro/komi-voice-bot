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

function participation_command(array $s, string $text): bool
{
    $id = (int)$s['id'];
    $peer = (int)$s['vk_id'];
    $weeklyEnabled = (bool)$s['weekly_enabled'];
    $inSettings = $s['state'] === 'settings';
    $weeklyStatus = static fn(bool $enabled) => 'Быд вежонся казьтӧд: ' . ($enabled ? 'Лэдзӧма.' : 'Тупкӧма.');
    $command = preg_replace('/\s+/u', ' ', trim($text));
    if ($text === 'Прогресс' || $text === '/progress') {
        $p = speaker_progress($id);
        $reply = "Талун кежлӧ прогрессыд:\nТалун гижин: {$p['today']} Ставыс: {$p['total']}";
    } elseif ($text === '/settings') {
        // Explicit recovery command for clients that ignore keyboard edits.
        $inSettings = true;
        speaker_update($id, ['state' => 'settings']);
        $reply = $weeklyStatus($weeklyEnabled);
    } elseif (in_array($text, ['Меню', '/menu', 'Ладмӧдӧм'], true)) {
        if (vk_replace_keyboard($peer, settings_keyboard($weeklyEnabled))) {
            speaker_update($id, ['state' => 'settings']);
        } else {
            error_log('Menu: VK could not update the existing keyboard');
        }
        return true;
    } elseif (in_array($command, [WEEKLY_ON_LABEL, WEEKLY_OFF_LABEL, '/weekly on', '/weekly off'], true)) {
        $weeklyEnabled = $command === WEEKLY_ON_LABEL || $command === '/weekly on';
        speaker_update($id, ['weekly_enabled' => (int)$weeklyEnabled]);
        $reply = $weeklyStatus($weeklyEnabled);
    } elseif ($command === '/weekly' || str_starts_with($command, '/weekly ')) {
        $reply = $weeklyStatus($weeklyEnabled) . "\n/weekly on — Лэдзӧма\n/weekly off — Тупкӧма";
    } else {
        return false;
    }
    vk_send($peer, $reply, $inSettings ? settings_keyboard($weeklyEnabled) : active_keyboard($peer));
    return true;
}
