<?php
function ui_catalog(): array
{
    static $catalog;
    return $catalog ??= require __DIR__ . '/_ui_catalog.php';
}

function ui_overrides(): array
{
    static $overrides;
    if ($overrides !== null) return $overrides;
    try {
        $rows = db()->query('SELECT label_id, wording FROM admin_ui_labels')->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $error) {
        // Older installations start with the built-in wording until the first edit.
        if ($error->getCode() !== '42S02') throw $error;
        $rows = [];
    }
    $overrides = [];
    foreach (ui_catalog() as $section) {
        foreach (array_keys($section) as $label) {
            $id = hash('sha256', $label);
            if (isset($rows[$id])) $overrides[$label] = $rows[$id];
        }
    }
    return $overrides;
}

function ui_text(string $label): string
{
    return ui_overrides()[$label] ?? $label;
}

function ui_save(string $original, string $value, string $version): bool
{
    db()->exec('CREATE TABLE IF NOT EXISTS admin_ui_labels (
        label_id CHAR(64) CHARACTER SET ascii PRIMARY KEY,
        wording TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $id = hash('sha256', $original);
    return queue_locked(function () use ($original, $value, $version, $id) {
        $current = db_val('SELECT wording FROM admin_ui_labels WHERE label_id=? FOR UPDATE', [$id]) ?? $original;
        if (!hash_equals(hash('sha256', $current), $version)) return false;
        if ($value === $original) {
            db()->prepare('DELETE FROM admin_ui_labels WHERE label_id=?')->execute([$id]);
        } else {
            db()->prepare('INSERT INTO admin_ui_labels (label_id,wording) VALUES (?,?)
                ON DUPLICATE KEY UPDATE wording=VALUES(wording)')->execute([$id,$value]);
        }
        return true;
    });
}
