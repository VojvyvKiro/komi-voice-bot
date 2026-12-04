<?php
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/_ui_text.php';
header('Cache-Control: no-store');
$section = ($_GET['section'] ?? '') === 'index' ? 'index' : 'phrases';
$englishByLabel = ui_catalog()[$section];
$labels = array_keys($englishByLabel);
$originals = array_combine(array_map(fn($s) => hash('sha256', $s), $labels), $labels);
$error = '';
$id = '';
$draft = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($adminCsrf, $_POST['csrf'])) {
        http_response_code(403);
        exit('Восьты листбоксӧ выльысь.');
    }
    $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
    $draft = is_string($_POST['wording'] ?? null) ? trim($_POST['wording']) : '';
    $version = is_string($_POST['version'] ?? null) ? $_POST['version'] : '';
    if (!isset($originals[$id]) || $draft === '' || !mb_check_encoding($draft,'UTF-8') || mb_strlen($draft)>3000) {
        http_response_code(422);
        $error = 'Гиж текст (1–3000 пас).';
    } elseif (!ui_save($originals[$id], $draft, $version)) {
        http_response_code(409);
        $error = 'Гижӧдыс вежсьӧма нин. Ӧткодя видлӧд да видз выльысь.';
    } else {
        header('Location: interface.php?section='.$section.'&saved='.$id.'#label-'.$id, true, 303);
        exit;
    }
}
?>
<!doctype html><html lang="kv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Интерфейс лӧсьӧдӧм · FU-Lab</title>
<style>
*{box-sizing:border-box}body{max-width:850px;margin:24px auto;padding:0 16px;background:#f5f7fa;color:#243246;font:16px/1.5 system-ui,sans-serif}
nav{display:flex;flex-wrap:wrap;gap:18px}a{color:#245a9b}form{background:white;border:1px solid #dbe2eb;border-radius:8px;margin:12px 0;padding:16px}
textarea,input[type=search]{display:block;width:100%;font:inherit;padding:8px}textarea{margin:8px 0}label{overflow-wrap:anywhere}button{padding:7px 14px;cursor:pointer}strong{margin-left:12px}
</style></head><body>
<a href="<?=$section?>.php">← Бӧр</a><h1>Интерфейс лӧсьӧдӧм</h1>
<nav><a href="?section=phrases">Сёрникузяяс</a><a href="?section=index">Аудиоюӧръяс</a></nav>
<h2><?=$section==='phrases'?'Сёрникузяяс':'Аудиоюӧръяс'?></h2>
<label for="search">Корсьны</label><input id="search" type="search">
<?php foreach ($originals as $key => $original): $current=ui_text($original); ?>
<form method="post" id="label-<?=$key?>" data-original="<?=e($original)?>">
<input type="hidden" name="csrf" value="<?=e($adminCsrf)?>">
<input type="hidden" name="id" value="<?=$key?>">
<input type="hidden" name="version" value="<?=hash('sha256',$current)?>">
<label lang="en" for="text-<?=$key?>"><?=e($englishByLabel[$original])?></label>
<textarea name="wording" id="text-<?=$key?>" rows="2" required maxlength="3000"><?=e($error && $key===$id ? $draft : $current)?></textarea>
<button>Видзны</button>
<?php if ($error && $key===$id): ?><strong role="alert"><?=e($error)?></strong> <span><?=e($current)?></span>
<?php elseif (($_GET['saved']??'')===$key): ?><strong role="status">Видзӧма.</strong><?php endif?>
</form>
<?php endforeach?>
<script>
document.getElementById('search').addEventListener('input', event => {
    const query = event.target.value.trim().toLowerCase();
    for (const form of document.forms) {
        const words = [form.querySelector('label').textContent, form.elements.wording.value, form.dataset.original].join(' ');
        form.hidden = !words.toLowerCase().includes(query);
    }
});
</script></body></html>
