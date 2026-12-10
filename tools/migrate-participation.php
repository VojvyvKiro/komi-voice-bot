<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../db.php';

db()->exec("ALTER TABLE speakers
    ADD COLUMN IF NOT EXISTS recording_hint_sent TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS weekly_enabled TINYINT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS last_weekly DATE NULL");
echo "Профили участников готовы.\n";
