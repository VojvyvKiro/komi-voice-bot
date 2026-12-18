<?php
/** Подписи кнопок и список районов можно править здесь. */
function regions(): array
{
    return [
        1 => 'Сыктывкар',
        2 => 'Кулӧмдін, Кӧрткерӧс',
        3 => 'Изьва, Чилимдін, Печӧра, Усинск, Инта, Вӧркута',
        4 => 'Мылдін, Вуктыл, Сосногорск, Ухта',
        5 => 'Удора',
        6 => 'Емдін, Емва',
        7 => 'Сыктыв, Сыктывдін',
        8 => 'Луздор, Койгорт',
        9 => 'Перым му',
        10 => 'Кола кӧдж, Яран кытш, Ямал Яран кытш',
        11 => 'Мукӧд',
    ];
}

function keyboard(array $rows): array
{
    return ['one_time' => false, 'inline' => false, 'buttons' => array_map(
        static fn(array $row) => array_map(static fn(string $label) => [
            'action' => ['type' => 'text', 'label' => $label], 'color' => match ($label) {
                'Лэдза' => 'positive',
                'Заводитны' => 'primary',
                default => 'secondary',
            },
        ], $row), $rows
    )];
}

function active_keyboard(int $peerId): array
{
    $keys = keyboard([['Водзӧ', 'Меню', 'Бӧр']]);
    // Bind the button to the take visible when this keyboard was sent.
    $lastId = db_val('SELECT r.id FROM recordings r JOIN speakers s ON s.id=r.speaker_id
        WHERE s.vk_id=? ORDER BY r.id DESC LIMIT 1', [$peerId]);
    $keys['buttons'][0][2]['action']['payload'] = json_encode([
        'action' => 'undo_last', 'recording_id' => (int)$lastId,
    ], JSON_THROW_ON_ERROR);
    return $keys;
}

const WEEKLY_OFF_LABEL = 'Оз ков уськӧдны тӧд вылӧ';
const WEEKLY_ON_LABEL = 'Быд вежон ыстыны юӧр';

function settings_keyboard(bool $weeklyEnabled): array
{
    $menu = keyboard([
        ['Прогресс'],
        [$weeklyEnabled ? WEEKLY_OFF_LABEL : WEEKLY_ON_LABEL],
        ['Вежны подув юӧр'],
        ['Тупкыны меню'],
    ]);
    foreach ([0, 1, 2] as $row) {
        $menu['buttons'][$row][0]['color'] = 'primary';
    }
    return $menu;
}

function ask_region(int $peerId, bool $canGoBack = false): void
{
    $text = "Кӧні тэ чужин? Бӧрйы чужан район:\n\n";
    foreach (regions() as $number => $label) $text .= "$number) $label\n";
    $rows = [
        ['1', '2', '3', '4'], ['5', '6', '7', '8'], ['9', '10', '11'],
    ];
    if ($canGoBack) $rows[] = ['Шӧр менюӧ'];
    vk_send($peerId, $text . "\nГиж номерсӧ либӧ нимсӧ.", keyboard($rows));
}

function normalize_region(string $text): ?string
{
    $text = mb_strtolower(trim($text));
    foreach (regions() as $number => $label) {
        if ($text === (string)$number || $text === mb_strtolower($label)) return $label;
        foreach (explode(', ', $label) as $place) {
            if ($text === mb_strtolower($place)) return $label;
        }
    }
    return null;
}

function ask_consent(int $peerId): void
{
    vk_send($peerId,
        "Аттьӧ! Медшӧр юалӧм:\n\n" .
        "Лэдзан-ӧ вӧдитчыны тэнад аудиоюӧръясӧн коми синтезатор да " .
        "тӧдмалысь система велӧдӧм вылӧ? Аудиоюӧръясыс сетчӧны " .
        "Финн-йӧгралӧн регион кывъяссӧ лыдпасаланінӧ (FU-Lab'ӧ).\n\n" .
        "Личкы «Лэдза» либӧ «Ог лэдз».", keyboard([['Лэдза', 'Ог лэдз']])
    );
}

function show_phrase(int $peerId, array $phrase): void
{
    $keys = active_keyboard($peerId);
    $needsHint = db_val('SELECT 1 FROM speakers s WHERE s.vk_id=?
        AND s.recording_hint_sent=0
        AND NOT EXISTS (SELECT 1 FROM recordings r WHERE r.speaker_id=s.id)', [$peerId]);
    if ($needsHint) {
        $hint = "Здук мысти петас медводдза сёрникузя.\n"
            . "Кутӧмӧн личкы микрофон пас да лыддьы сійӧс горӧн. Он кӧ кӧсйы сійӧс лыддьыны, личкы «Водзӧ».";
        if (!vk_send($peerId, $hint)) throw new RuntimeException('Could not send recording instructions');
        db()->prepare('UPDATE speakers SET recording_hint_sent=1 WHERE vk_id=?')->execute([$peerId]);
    }
    $text = "«" . $phrase['text'] . "»\n\u{2800}\n\u{2800}\n\u{2800}\n☼ ☼ ☼";
    if (!vk_send($peerId, $text, $keys)) throw new RuntimeException('Could not send phrase');
}
