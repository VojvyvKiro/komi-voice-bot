<?php
/**
 * Админка: список записей + модерация
 */
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/_ui_text.php';
require_once __DIR__ . '/_audio.php';

// ── Действия (POST) ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_action_review();
    if (($_POST['action'] ?? '') === 'save_transcript' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        $st = db()->prepare('SELECT r.file, r.status, r.transcript, p.text AS original FROM recordings r JOIN phrases p ON p.id = r.phrase_id WHERE r.id = ?');
        $st->execute([(int)$_POST['recording_id']]);
        $saved = $st->fetch();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['audioFile' => $saved['file'], 'audioVersion' => audio_version($saved), 'text' => $saved['transcript'], 'original' => $saved['original'],
            'version' => hash('sha256', $saved['transcript'])], JSON_THROW_ON_ERROR);
        exit;
    }
    $returnStatus = $_POST['return_status'] ?? 'uploaded';
    if (!in_array($returnStatus, ['uploaded', 'approved', 'rejected', 'all'], true)) $returnStatus = 'uploaded';
    $returnPage = max(1, (int)($_POST['return_page'] ?? 1));
    $target = (int)($_POST['recording_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $leavesList = $action === 'delete_audio'
        || ($action === 'approve' && in_array($returnStatus, ['rejected', 'uploaded'], true))
        || ($action === 'reject' && in_array($returnStatus, ['approved', 'uploaded'], true));
    if ($leavesList) {
        $target = (int)($_POST['neighbor'] ?? 0);
    }
    $fragment = '#recording-' . $target;
    if (isset($_POST['viewport'])) {
        $fragment = '#review=' . $target . ',' . (int)$_POST['viewport']
            . ',' . (int)$_POST['left'] . ',' . (int)$_POST['scroll'];
    }
    header('Location: index.php?status=' . $returnStatus . '&page=' . $returnPage . $fragment, true, 303);
    exit;
}

// ── Данные ──────────────────────────────────────────────────
$onlyStatus = $_GET['status'] ?? 'uploaded';
$allowed = ['uploaded', 'approved', 'rejected', 'all'];
if (!in_array($onlyStatus, $allowed, true)) $onlyStatus = 'uploaded';

$stats = db()->query(
    "SELECT status, COUNT(*) c FROM recordings GROUP BY status"
)->fetchAll();
$cnt = [];
foreach ($stats as $st) $cnt[$st['status']] = (int)$st['c'];
$cntAll = array_sum($cnt);
$pageSize = 300;
$total = $onlyStatus === 'all' ? $cntAll : ($cnt[$onlyStatus] ?? 0);
$pages = max(1, (int)ceil($total / $pageSize));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$where  = $onlyStatus === 'all' ? '' : 'WHERE r.status = ' . db()->quote($onlyStatus);
$sql = "SELECT r.id, r.file, r.duration, r.status, UNIX_TIMESTAMP(r.created_at) AS created_ts,
               p.text AS phrase_text, p.id AS phrase_id, r.transcript,
               s.vk_id, s.age, s.gender, s.dialect, s.region, s.consent
        FROM recordings r
        JOIN phrases p ON p.id = r.phrase_id
        JOIN speakers s ON s.id = r.speaker_id
        $where
        ORDER BY r.id DESC
        LIMIT $pageSize OFFSET $offset";
$rows = db()->query($sql)->fetchAll();


function recording_pages(string $status, int $page, int $pages): void
{
    if ($pages <= 1) return;
    ?>
    <nav class="tabs pages">
      <?php if ($page > 1): ?><a href="?status=<?=$status?>&amp;page=<?=$page-1?>">← <?=e(ui_text('Бӧр'))?></a><?php endif ?>
      <?php for ($n = 1; $n <= $pages; $n++): ?>
        <?php if ($n !== 1 && $n !== $pages && abs($n - $page) > 2): ?>
          <?php if (abs($n - $page) === 3): ?> … <?php endif ?>
        <?php else: ?>
          <a <?= $n === $page ? 'class="active" aria-current="page"' : '' ?> href="?status=<?=$status?>&amp;page=<?=$n?>"><?=$n?></a>
        <?php endif ?>
      <?php endfor ?>
      <?php if ($page < $pages): ?><a href="?status=<?=$status?>&amp;page=<?=$page+1?>"><?=e(ui_text('Водзӧ →'))?></a><?php endif ?>
    </nav>
    <?php
}

$statusLabels = [
    'uploaded' => ui_text('Видлалӧм вылӧ'),
    'approved' => ui_text('Лӧсялӧ'),
    'rejected' => ui_text('Оз лӧсяв'),
];
$genderLabels = [
    'male' => ui_text('Ай'),
    'female' => ui_text('Ань'),
    'other' => ui_text('Мӧд'),
    'undeclared' => ui_text('Абу индӧма'),
];
$dialectLabels = [
    'сысольский' => ui_text('Сыктывса'),
    'ижемский' => ui_text('Изьваса'),
    'верхневычегодский' => ui_text('Вылыс эжваса'),
    'другой' => ui_text('Мӧд'),
];

?>
<!doctype html>
<html lang="kv">
<head>
<meta charset="utf-8">
<title><?=e(ui_text('FU-Lab — аудиоюӧръяс видлалӧм'))?></title>
<style>
  body { font-family: -apple-system, 'Segoe UI', sans-serif; margin: 24px; background: #f6f7f9; color: #1d2733; }
  h1 { font-size: 20px; }
  .panel-heading { display: flex; align-items: baseline; justify-content: space-between; gap: 8px 20px; flex-wrap: wrap; }
  .interface-link { margin-left: auto; padding: 5px 0; font-size: 13px; color: #536375; text-decoration: none; }
  .interface-link:hover, .interface-link:focus-visible { text-decoration: underline; }
  .tabs a { display: inline-block; padding: 6px 12px; margin-right: 6px; border-radius: 6px; text-decoration: none; color: #244; background: #e2e7ee; }
  .tabs a.active { background: #2b5f9e; color: #fff; }
  .pages { margin: 14px 0; line-height: 2; }
  table { border-collapse: collapse; width: 100%; margin-top: 14px; background: #fff; }
  th, td { padding: 8px 10px; border-bottom: 1px solid #e3e7ec; font-size: 14px; text-align: left; vertical-align: top; }
  th { background: #eef1f5; font-weight: 600; }
  .badge { padding: 2px 8px; border-radius: 10px; font-size: 12px; }
  .uploaded { background: #fff3cd; color: #664d03; }
  .approved { background: #d1e7dd; color: #0f5132; }
  .rejected { background: #f8d7da; color: #842029; }
  audio { height: 32px; }
  .btn { border: 0; padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 13px; }
  .ok { background: #198754; color: #fff; }
  .rej { background: #dc3545; color: #fff; }
  form { display: inline; }
  .edit-text { margin: 0; }
  .edit-text summary { cursor: text; list-style: none; white-space: pre-wrap; border-bottom: 1px dashed #aab5c2; }
  .edit-text summary::-webkit-details-marker { display: none; }
  .edit-text[open] summary { display: none; }
  .edit-text form { display: block; margin-top: 8px; }
  .edit-text textarea { display: block; box-sizing: border-box; width: 100%; min-width: 220px; min-height: 100px; margin: 6px 0; font: inherit; }
  .original-text { display: block; margin-top: 8px; color: #667; }
  .original-text[hidden] { display: none; }
  .save { background: #2b5f9e; color: #fff; }
  .audio-meta { display:flex; align-items:center; justify-content:space-between; color:#667; font-size:11px; }
  .trim-link { border:0; background:transparent; color:#2b5f9e; cursor:pointer; padding:5px; }
  #trim { border:0; border-radius:12px; width:min(760px,85vw); color:inherit; padding:22px; }
  #trim::backdrop { background:#14203180; }
  #trim h2 { font-size:18px; margin:0 36px 12px 0; }
  #trim .close-editor { position:absolute; top:10px; right:10px; background:transparent; color:#41536a; font-size:26px; width:40px; height:40px; padding:0; }
  #trim .close-editor:hover { background:#e9eff7; }
  #trim .gain { display:flex; align-items:center; gap:10px; margin-top:14px; }
  #trim .gain input { flex:1; min-width:60px; padding:0; accent-color:#2b5f9e; }
  #trim .gain span { font-variant-numeric:tabular-nums; min-width:56px; text-align:right; }
  #trim .zoom-tools { display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
  #trim .zoom-tools button { min-width:38px; min-height:36px; background:#e9eff7; color:#204870; font-weight:600; }
  #trim .zoom-tools button:nth-child(-n+2) { font-size:18px; }
  #trim .window-play { margin-left:auto; }
  #trim .scale { color:#41536a; font-size:13px; }
  #trim .ruler { display:flex; justify-content:space-between; color:#536375; font:12px monospace; margin-bottom:4px; }
  #trim .wave { position:relative; overflow:hidden; }
  #trim .playhead { position:absolute; inset:0 auto 0 0; width:3px; background:#141928; box-shadow:0 0 0 1px white; pointer-events:none; }
  #trim select { padding:6px; border:1px solid #abb8ca; border-radius:5px; font:inherit; }
  #trim output { margin-left:auto; font-variant-numeric:tabular-nums; }
  #trim canvas { display:block; width:100%; height:150px; cursor:crosshair; touch-action:none; }
  #trim .pan { width:100%; margin:6px 0 0; padding:0; accent-color:#2b5f9e; }
  #trim input { width:86px; padding:5px; }
  #trim .tools[hidden] { display:none; }
  #trim .tools { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:14px; }
  #trim [role=alert] { color:#a22; }
  #trim button:disabled { opacity:.5; }
</style>
</head>
<body>
<header class="panel-heading">
  <h1><?=e(ui_text('Аудиоюӧръяс видлалӧм'))?></h1>
  <a class="interface-link" href="interface.php?section=index">Интерфейс лӧсьӧдӧм</a>
</header>
<p>
  <?=e(ui_text('Став аудиоюӧрыс:'))?> <b><?= $cntAll ?></b> — <?=e(ui_text('Видлалӧм вылӧ:'))?> <b><?= $cnt['uploaded'] ?? 0 ?></b>, <?=e(ui_text('Лӧсяланаӧсь:'))?> <b><?= $cnt['approved'] ?? 0 ?></b>, <?=e(ui_text('Оз лӧсявны:'))?> <b><?= $cnt['rejected'] ?? 0 ?></b>
</p>

<div class="tabs">
  <a href="phrases.php"><?=e(ui_text('Сёрникузяяс'))?></a>
  <a class="<?= $onlyStatus === 'uploaded' ? 'active' : '' ?>" href="?status=uploaded"><?=e(ui_text('Видлалӧм вылӧ'))?></a>
  <a class="<?= $onlyStatus === 'approved' ? 'active' : '' ?>" href="?status=approved"><?=e(ui_text('Лӧсяланаӧсь'))?></a>
  <a class="<?= $onlyStatus === 'rejected' ? 'active' : '' ?>" href="?status=rejected"><?=e(ui_text('Оз лӧсявны'))?></a>
  <a class="<?= $onlyStatus === 'all' ? 'active' : '' ?>" href="?status=all"><?=e(ui_text('Ставыс'))?></a>
  <a href="export.php"><?=e(ui_text('Сӧвтны CSV файл'))?></a>
</div>

<?php recording_pages($onlyStatus, $page, $pages); ?>
<table>
  <tr>
    <th>ID</th><th><?=e(ui_text('Аудио'))?></th><th><?=e(ui_text('Сёрникузя'))?></th><th><?=e(ui_text('Лыддьысь'))?></th><th><?=e(ui_text('Чужан район / сёрнисикас'))?></th><th><?=e(ui_text('Видлалӧм'))?></th><th><?=e(ui_text('Кад'))?> (UTC+3)</th><th><?=e(ui_text('Вӧчӧмъяс'))?></th>
  </tr>
<?php if (!$rows): ?>
  <tr><td colspan="8"><?=e(ui_text('Аудиоюӧръяс абуӧсь.'))?></td></tr>
<?php endif; ?>
<?php foreach ($rows as $i => $r): ?>
  <?php $recordingText = $r['transcript'] ?? $r['phrase_text']; ?>
  <tr id="recording-<?= (int)$r['id'] ?>">
    <td><?= (int)$r['id'] ?></td>
    <td class="audio-cell">
      <audio controls preload="none" src="audio.php?f=<?= rawurlencode($r['file']) ?>"></audio>
      <div class="audio-meta"><span><?= e($r['file']) ?> (<?= (float)$r['duration'] ?> <?=e(ui_text('сек.'))?>)</span>
        <button type="button" class="trim-link"><?=e(ui_text('Лӧсьӧдны'))?></button>
      </div>
    </td>
    <td style="max-width:320px">
      <details class="edit-text">
        <summary title="<?=e(ui_text('Личкы, медым вежны гижӧдсӧ'))?>"><?= e($recordingText) ?></summary>
        <form method="post" action="index.php">
          <input type="hidden" name="csrf" value="<?= e($adminCsrf) ?>">
          <input type="hidden" name="recording_id" value="<?= (int)$r['id'] ?>">
          <input type="hidden" name="return_status" value="<?= e($onlyStatus) ?>">
          <input type="hidden" name="return_page" value="<?=$page?>">
          <input type="hidden" name="text_version" value="<?= e(hash('sha256', $recordingText)) ?>">
          <label for="transcript-<?= (int)$r['id'] ?>"><?=e(ui_text('Аудиоюӧрлӧн текст'))?></label>
          <textarea id="transcript-<?= (int)$r['id'] ?>" name="transcript" rows="4" required><?= e($recordingText) ?></textarea>
          <button class="btn save" name="action" value="save_transcript"><?=e(ui_text('Видзны'))?></button>
          <button class="btn" type="button" onclick="this.form.reset(); this.closest('details').open = false;"><?=e(ui_text('Бӧр'))?></button>
          <span role="alert"></span>
        </form>
      </details>
      <small class="original-text" <?= $recordingText === $r['phrase_text'] ? 'hidden' : '' ?>><?=e(ui_text('Медводдза текст:'))?> <?= e($r['phrase_text']) ?></small>
    </td>
    <td>
      vk <?= (int)$r['vk_id'] ?><br>
      <?= e($genderLabels[$r['gender']] ?? $r['gender']) ?>, <?= $r['age'] !== null ? (int)$r['age'] . ' ' . e(ui_text('арӧс')) : '—' ?>
      <?= ((int)$r['consent'] === 1) ? '' : '<br><b style="color:#b02a37">'.e(ui_text('Лэдзӧм абу!')).'</b>' ?>
    </td>
    <td><?= e($r['region'] ?? '—') ?><br><small><?= e($dialectLabels[$r['dialect'] ?? ''] ?? (string)$r['dialect']) ?></small></td>
    <td><span class="badge <?= e($r['status']) ?>"><?= e($statusLabels[$r['status']] ?? $r['status']) ?></span></td>
    <td><?= e(admin_time($r['created_ts'])) ?></td>
    <td>
        <form method="post" class="review">
          <input type="hidden" name="neighbor" value="<?=(int)($rows[$i+1]['id'] ?? $rows[$i-1]['id'] ?? 0)?>">
          <input type="hidden" name="audio_version" value="<?=audio_version($r)?>">
          <input type="hidden" name="csrf" value="<?= e($adminCsrf) ?>">
          <input type="hidden" name="recording_id" value="<?= (int)$r['id'] ?>">
          <input type="hidden" name="return_status" value="<?= e($onlyStatus) ?>">
          <input type="hidden" name="return_page" value="<?=$page?>">
          <button class="btn ok" name="action" value="approve"><?=e(ui_text('Лӧсялӧ'))?></button>
          <?php if ($onlyStatus === 'rejected'): ?>
            <button class="btn rej" name="action" value="delete_audio" disabled><?=e(ui_text('Чышкыны'))?></button>
          <?php else: ?>
            <button class="btn rej" name="action" value="reject"><?=e(ui_text('Оз лӧсяв'))?></button>
          <?php endif ?>
        </form>

    </td>
  </tr>
<?php endforeach; ?>
</table>
<?php recording_pages($onlyStatus, $page, $pages); ?>
<script>
const uiOverrides = <?=json_encode((object)ui_overrides(), JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE)?>;
const uiText = text => uiOverrides[text] ?? text;

// Restore the next row at the old row's height even if new recordings arrived.
document.addEventListener('submit', event => {
  const form = event.target;
  if (!form.matches('.review')) return;
  const row = form.closest('tr');
  const status = form.elements.return_status.value;
  const action = event.submitter?.value;
  const leaves = action === 'delete_audio' ||
    (status !== 'all' && status !== (action === 'approve' ? 'approved' : 'rejected'));
  const anchor = leaves && !row.nextElementSibling ? row.previousElementSibling : row;
  const fields = {
    viewport: Math.round(anchor.getBoundingClientRect().top),
    left: Math.round(window.scrollX),
    scroll: Math.round(window.scrollY)
  };
  for (const [name, value] of Object.entries(fields)) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    form.append(input);
  }
});

const position = location.hash.match(/^#review=(\d+),(-?\d+),(\d+),(\d+)$/);
if (position) {
  const [, id, top, left, scroll] = position.map(Number);
  const target = document.getElementById('recording-' + id);
  const y = target ? window.scrollY + target.getBoundingClientRect().top - top : scroll;
  history.replaceState(null, '', location.pathname + location.search);
  window.scrollTo(left, id === 0 ? document.body.scrollHeight : y);
}

document.querySelectorAll('.edit-text').forEach(editor => {
  editor.addEventListener('toggle', () => {
    if (editor.open) editor.querySelector('textarea').focus({preventScroll: true});
  });
  const form = editor.querySelector('form');
  const input = form.elements.transcript;
  const summary = editor.querySelector('summary');
  const error = form.querySelector('[role=alert]');
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (input.readOnly) return;
    const data = new FormData(form);
    data.set('action', 'save_transcript');
    error.textContent = '';
    input.readOnly = true;
    const buttons = form.querySelectorAll('button');
    buttons.forEach(button => button.disabled = true);
    try {
      const response = await fetch(form.getAttribute('action'), {method: 'POST', body: data, headers: {Accept: 'application/json'}});
      if (!response.ok) throw new Error(String(response.status));
      const saved = await response.json();
      const row = editor.closest('tr');
      const top = row.getBoundingClientRect().top;
      input.defaultValue = input.value = saved.text;
      summary.textContent = saved.text;
      form.elements.text_version.value = saved.version;
      const currentFile = new URL(row.querySelector('audio').src).searchParams.get('f');
      if (currentFile === saved.audioFile) {
        row.querySelector('[name=audio_version]').value = saved.audioVersion;
      }
      editor.nextElementSibling.hidden = saved.text === saved.original;
      editor.open = false;
      summary.focus({preventScroll: true});
      window.scrollBy(0, row.getBoundingClientRect().top - top);
    } catch (err) {
      error.textContent = err.message === '409'
        ? uiText('Гижӧдыс вежсьӧма нин. Копируй ассьыд гижӧдтӧ да выльысь восьты лист боксӧ.')
        : uiText('Гижӧдыс эз видзсьы. Видлы нӧшта ӧтчыд.');
    } finally {
      input.readOnly = false;
      buttons.forEach(button => button.disabled = false);
    }
  });
});
</script>
<?php require __DIR__ . '/_trim.php'; ?>
</body>
</html>
