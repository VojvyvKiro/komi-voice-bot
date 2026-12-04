<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../participation.php';

db()->exec("ALTER TABLE speakers
    ADD COLUMN IF NOT EXISTS public_alias VARCHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS progress_interval TINYINT UNSIGNED NOT NULL DEFAULT 5,
    ADD COLUMN IF NOT EXISTS weekly_enabled TINYINT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS last_weekly DATE NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_speaker_public_alias (public_alias)");
$rows = db()->query('SELECT id,region,dialect,public_alias FROM speakers
    WHERE consent=1 AND public_alias IS NULL')->fetchAll();
foreach ($rows as $speaker) speaker_alias($speaker);
echo "Профили участников готовы.\n";
