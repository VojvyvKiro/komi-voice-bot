<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/vk_api.php';

function alias_prefix(array $speaker): string
{
    // Combined district options have one public label. Mixed/unknown options stay neutral.
    $region = normalize_region((string)($speaker['region'] ?? ''));
    $group = array_search($region, regions(), true);
    if (!$group || $group === 1 || $group >= 10) {
        return match (mb_strtolower(trim((string)($speaker['dialect'] ?? '')))) {
            'сысольский' => 'Syktyv', 'ижемский' => 'Izva', 'верхневычегодский' => 'Vylys-Ezhva',
            default => 'Komi',
        };
    }
    return match ($group) {
        2 => 'Vylys-Ezhva', 3 => 'Izva', 4 => 'Komi', 5 => 'Udora',
        6 => 'Ulys-Ezhva', 7 => 'Syktyv', 8 => 'Luz-Letka', 9 => 'Perem',
        default => 'Komi',
    };
}

function speaker_alias(array $speaker): string
{
    if (!empty($speaker['public_alias'])) return $speaker['public_alias'];
    $prefix = alias_prefix($speaker);
    $set = db()->prepare('UPDATE speakers SET public_alias=? WHERE id=? AND public_alias IS NULL');
    while (true) {
        $alias = $prefix . '-' . random_int(100000, 999999);
        try {
            $set->execute([$alias, $speaker['id']]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) continue;
            throw $e;
        }
        if ($set->rowCount()) return $alias;
        return (string)db_val('SELECT public_alias FROM speakers WHERE id=?', [$speaker['id']]);
    }
}

function speaker_progress(int $id, ?string $throughEvent = null): array
{
    $midnight = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
    $sql = "SELECT COUNT(*) AS total,
        COUNT(CASE WHEN created_at >= FROM_UNIXTIME(?) THEN 1 END) AS today,
        COUNT(CASE WHEN status='approved' THEN 1 END) AS approved,
        COUNT(CASE WHEN status='uploaded' THEN 1 END) AS pending,
        COUNT(CASE WHEN status='rejected' THEN 1 END) AS rejected
        FROM recordings WHERE speaker_id=?";
    $params = [$midnight->getTimestamp(), $id];
    if ($throughEvent !== null) {
        $sql .= ' AND id <= (SELECT id FROM recordings WHERE event_key=?)';
        $params[] = $throughEvent;
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetch();
}

function progress_text(array $p): string
{
    return "Тэнад аудиоюӧръяс\nТалун гижин: {$p['today']}. Ставыс: {$p['total']}.\n"
        . "Лӧсялӧ: {$p['approved']}. Видлалӧм вылӧ: {$p['pending']}. Оз лӧсяв: {$p['rejected']}.";
}

function progress_after_save(array $speaker, string $eventKey): void
{
    $every = (int)$speaker['progress_interval'];
    if (!$every) return;
    $p = speaker_progress((int)$speaker['id'], $eventKey);
    if ((int)$p['total'] % $every !== 0) return;
    $text = progress_text($p) . "\nАттьӧ! Кӧсъян кӧ, позьӧ водзӧ гижны. Дугдыны позьӧ коркӧть.\n/settings — Ладмӧдӧм.";
    // The callback recovery path can retry the same milestone.
    participation_send((int)$speaker['vk_id'], $text, 'progress:' . $eventKey);
}

function participation_send(int $peer, string $text, string $key): array
{
    $randomId = 1 + hexdec(substr(hash('sha256', $peer . ':' . $key), 0, 7));
    return vk_call('messages.send', ['user_id' => $peer, 'message' => $text, 'random_id' => $randomId]);
}

function rank_text(array $viewer): string
{
    $id = (int)$viewer['id'];
    $alias = speaker_alias($viewer);
    $st = db()->prepare("WITH scores AS (
        SELECT s.id, s.public_alias, COUNT(*) AS score FROM speakers s
        JOIN recordings r ON r.speaker_id=s.id AND r.status='approved'
        WHERE s.consent=1 GROUP BY s.id,s.public_alias
    ), ranked AS (
        SELECT scores.*, RANK() OVER (ORDER BY score DESC) AS place,
            ROW_NUMBER() OVER (ORDER BY score DESC,id) AS pos FROM scores
    ) SELECT * FROM ranked WHERE pos<=10 OR id=? ORDER BY pos");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    $profile = vk_user_info((int)$viewer['vk_id']);
    $name = trim(preg_replace('/[\[\]|@*\r\n]/u', '', ($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? '')));
    $own = $alias . ($name !== '' ? ' ([id' . (int)$viewer['vk_id'] . '|' . $name . '])' : ' (тэ)');
    $lines = ['Рейтинг · лӧсялана аудиоюӧръяс'];
    $ownLine = 'Тэнад места абу на: ' . $own . ' — 0';
    foreach ($rows as $row) {
        $mine = (int)$row['id'] === $id;
        $line = $row['place'] . '. ' . ($mine ? $own : $row['public_alias']) . ' — ' . $row['score'];
        if ((int)$row['pos'] <= 10) $lines[] = $line;
        if ($mine) $ownLine = (int)$row['pos'] <= 10 ? '' : 'Тэнад места: ' . $line;
    }
    if ($ownLine !== '') $lines[] = $ownLine;
    return implode("\n", $lines);
}

function participation_command(array $s, string $text): bool
{
    $id = (int)$s['id'];
    $peer = (int)$s['vk_id'];
    $parts = preg_split('/\s+/u', trim($text), 2);
    $arg = $parts[1] ?? '';
    $inSettings = $s['state'] === 'settings';
    if ($text === 'Рейтинг' || $text === '/rank') {
        $reply = rank_text($s);
    } elseif ($text === 'Менам гижӧмъяс' || $text === '/progress') {
        $reply = progress_text(speaker_progress($id)) . "\n/settings — Ладмӧдӧм.";
    } elseif ($text === '/settings' || $text === 'Ладмӧдӧм') {
        $inSettings = true;
        speaker_update($id, ['state' => 'settings']);
        $reply = speaker_alias($s) . "\n/name НИМ — вежны рейтингын нимтӧ.\n"
            . "/progress N — петкӧдлыны гижӧмъяслысь лыдсӧ быд N аудиоюӧр бӧрын (1–100). "
            . "Ӧні: {$s['progress_interval']}. /progress 0 — кусӧдны.\n"
            . "Вежонын ӧтчыд казьтыштӧм: " . ($s['weekly_enabled'] ? 'включитӧма' : 'кусӧдӧма')
            . ". /weekly off — кусӧдны, /weekly on — включитны.";
    } elseif ($parts[0] === '/name') {
        if (!preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}_-]{1,23}\z/u', $arg)) {
            $reply = 'Гиж /name да выль ним (2–24 шыпас, лыдпас, «-» либӧ «_»).';
        } else {
            try {
                speaker_update($id, ['public_alias' => $arg]);
                $reply = 'Рейтингын тэнад ним: ' . $arg;
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
                $reply = 'Татшӧм ним эм нин. Бӧрйы мӧдӧс.';
            }
        }
    } elseif ($parts[0] === '/progress') {
        if (!ctype_digit($arg) || strlen($arg)>3 || (int)$arg>100) {
            $reply = 'Гиж /progress да лыд 0-сянь 100-ӧдз.';
        } else {
            speaker_update($id, ['progress_interval' => (int)$arg]);
            $reply = (int)$arg ? 'Гижӧмъяслысь лыдсӧ петкӧдла быд ' . (int)$arg . ' аудиоюӧр бӧрын.'
                : 'Гижӧмъяслысь лыдсӧ позьӧ видзӧдлыны /progress пыр.';
        }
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
