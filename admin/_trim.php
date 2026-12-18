<dialog id="trim" aria-labelledby="trim-title">
  <h2 id="trim-title"><?=e(ui_text('Аудиоюӧр вежӧм'))?> · <span></span></h2>
  <p class="caption"></p>
  <div class="wave">
    <canvas width="1080" height="240"></canvas>
    <div class="playhead" hidden></div>
  </div>
  <div class="tools">
    <select aria-label="<?=e(ui_text('Лӧсьӧдны'))?>">
      <option value="keep"><?=e(ui_text('Кольны бӧрйӧм юкӧнсӧ'))?></option>
      <option value="remove"><?=e(ui_text('Чышкыны бӧрйӧм юкӧнсӧ'))?></option>
    </select>
    <output></output>
  </div>
  <div class="tools">
    <label><?=e(ui_text('Заводитчӧм'))?> <input type="number" min="0" step="0.001" required> <?=e(ui_text('сек.'))?></label>
    <label><?=e(ui_text('Пом'))?> <input type="number" min="0" step="0.001" required> <?=e(ui_text('сек.'))?></label>
  </div>
  <p role="alert"></p>
  <div class="tools">
    <button class="btn play"><?=e(ui_text('Кывзыны'))?></button>
    <button class="btn save"><?=e(ui_text('Видзны'))?></button>
    <button class="btn cancel"><?=e(ui_text('Бӧр'))?></button>
  </div>
</dialog>
<script>
(() => {
  const dialog = document.querySelector('#trim');
  const canvas = dialog.querySelector('canvas');
  const pen = canvas.getContext('2d');
  const [start, end] = dialog.querySelectorAll('input');
  const [play, save, cancel] = dialog.querySelectorAll('button');
  const error = dialog.querySelector('[role=alert]');
  const listen = play.textContent;
  const mode = dialog.querySelector('select');
  const head = dialog.querySelector('.playhead');
  const timer = dialog.querySelector('output');
  let context, buffer, cell, handle, version, request, frame;
  let sources = [];
  let saving = false;

  document.querySelectorAll('[value="delete_audio"]').forEach(button => {
    button.disabled = false;
    button.addEventListener('click', event => {
      if (!confirm(uiText('Чышкыны аудиоюӧрсӧ? Бӧр вӧчны оз позь.'))) event.preventDefault();
    });
  });

  function segments() {
    const a = start.valueAsNumber;
    const b = end.valueAsNumber;
    const duration = buffer.duration;
    const finish = b === Number(end.max) ? duration : b;
    return mode.value === 'keep' ? [[a, finish]] : [[0, a], [finish, duration]].filter(([x, y]) => y > x);
  }

  function displayTime(position, duration) {
    timer.textContent = position.toFixed(2) + ' / ' + duration.toFixed(2) + ' ' + uiText('сек.');
  }

  function stop() {
    cancelAnimationFrame(frame);
    for (const node of sources) {
      node.onended = null;
      node.stop();
    }
    sources = [];
    head.hidden = true;
    play.textContent = listen;
  }

  function draw() {
    const {width, height} = canvas;
    const a = start.valueAsNumber;
    const b = end.valueAsNumber;
    pen.fillStyle = '#edf1f6';
    pen.fillRect(0, 0, width, height);
    play.disabled = !buffer || saving || a < 0 || b > Number(end.max) || !(b - a >= 0.0499);
    const remove = mode.value === 'remove';
    const result = remove ? Number(end.max) - (b - a) : b - a;
    if (result < 0.0499) play.disabled = true;
    save.disabled = play.disabled || (a === 0 && b === Number(end.max));
    mode.disabled = !buffer || saving;
    timer.textContent = '';
    if (!play.disabled) displayTime(0, result);
    start.disabled = end.disabled = saving || !buffer;
    cancel.disabled = saving;
    if (!buffer) return;
    const samples = buffer.getChannelData(0);
    const left = width * a / buffer.duration;
    const right = width * b / buffer.duration;
    if (remove) {
      pen.fillStyle = '#d2e6ff';
      pen.fillRect(0, 0, width, height);
    }
    pen.fillStyle = remove ? '#ffe4df' : '#d2e6ff';
    pen.fillRect(left, 0, right - left, height);
    for (let x = 0; x < width; x++) {
      const limit = Math.floor((x + 1) * samples.length / width);
      let peak = 0;
      for (let i = Math.floor(x * samples.length / width); i < limit; i++) {
        peak = Math.max(peak, Math.abs(samples[i]));
      }
      const h = Math.max(2, peak * height);
      const selected = x >= left && x <= right;
      pen.fillStyle = selected !== remove ? '#205990' : (remove ? '#bb5044' : '#9aaaba');
      pen.fillRect(x, (height - h) / 2, 1, h);
    }
    pen.fillStyle = '#104579';
    for (const x of [left, right]) pen.fillRect(x - 4, 0, 8, height);
  }

  function move(event) {
    if (!buffer || saving) return;
    const box = canvas.getBoundingClientRect();
    const time = (event.clientX - box.left) / box.width * buffer.duration;
    if (event.type === 'pointerdown') {
      canvas.setPointerCapture(event.pointerId);
      handle = Math.abs(time - start.value) <= Math.abs(time - end.value) ? start : end;
    }
    if (!canvas.hasPointerCapture(event.pointerId)) return;
    stop();
    const lower = handle === start ? 0 : Number(start.value) + 0.051;
    const upper = handle === end ? Number(end.max) : Number(end.value) - 0.051;
    handle.value = Math.max(lower, Math.min(upper, time)).toFixed(3);
    draw();
  }
  canvas.onpointerdown = canvas.onpointermove = move;
  mode.onchange = start.oninput = end.oninput = () => {
    stop();
    error.textContent = '';
    draw();
  };
  play.onclick = () => {
    if (sources.length) {
      stop();
      draw();
      return;
    }
    context.resume();
    const ranges = segments();
    const began = context.currentTime;
    let length = 0;
    for (const [from, to] of ranges) {
      const node = context.createBufferSource();
      node.buffer = buffer;
      node.connect(context.destination);
      node.start(began + length, from, to - from);
      sources.push(node);
      length += to - from;
    }
    sources.at(-1).onended = () => {
      stop();
      displayTime(length, length);
    };
    play.textContent = uiText('Сувтӧдны');
    head.hidden = false;
    function tick() {
      const elapsed = Math.min(length, context.currentTime - began);
      let offset = elapsed;
      for (const [from, to] of ranges) {
        if (offset < to - from || to === ranges.at(-1)[1]) {
          head.style.left = (100 * (from + offset) / buffer.duration) + '%';
          break;
        }
        offset -= to - from;
      }
      displayTime(elapsed, length);
      frame = requestAnimationFrame(tick);
    }
    tick();
  };
  cancel.onclick = () => dialog.close();
  dialog.oncancel = event => { if (saving) event.preventDefault(); };
  dialog.onclose = () => {
    stop();
    request.abort();
    buffer = null;
  };

  async function openEditor(target) {
    cell = target;
    const row = cell.closest('tr');
    const audio = cell.querySelector('audio');
    audio.pause();
    version = row.querySelector('[name=audio_version]').value;
    dialog.querySelector('h2 span').textContent = '№ ' + row.cells[0].textContent.trim();
    dialog.querySelector('.caption').textContent = row.querySelector('summary').textContent;
    error.textContent = '…';
    mode.value = 'keep';
    start.value = end.value = '';
    buffer = null;
    draw();
    dialog.showModal();
    request = new AbortController();
    const {signal} = request;
    try {
      context ??= new AudioContext();
      const response = await fetch(audio.src, {signal});
      if (!response.ok) throw Error();
      const decoded = await context.decodeAudioData(await response.arrayBuffer());
      if (signal.aborted) return;
      buffer = decoded;
      start.value = 0;
      start.max = end.max = end.value = decoded.duration.toFixed(3);
      error.textContent = '';
      draw();
    } catch {
      if (!signal.aborted) error.textContent = uiText('Эз артмы вежны аудиоюӧрсӧ.');
    }
  }

  document.querySelectorAll('.audio-cell').forEach(target => {
    target.addEventListener('contextmenu', event => {
      event.preventDefault();
      openEditor(target);
    }, true);
    target.querySelector('button').onclick = () => openEditor(target);
  });

  save.onclick = async () => {
    stop();
    const question = mode.value === 'keep' ? 'Видзны сӧмын бӧрйӧм юкӧнсӧ?' : 'Чышкыны бӧрйӧм юкӧнсӧ?';
    if (saving || !confirm(uiText(question))) return;
    saving = true;
    draw();
    error.textContent = '…';
    const form = cell.closest('tr').querySelector('.review');
    const data = new FormData(form);
    data.set('action', 'trim_audio');
    data.set('audio_version', version);
    data.set('mode', mode.value);
    data.set('start', start.value);
    data.set('end', end.value);
    try {
      const response = await fetch('index.php', {method:'POST', body:data});
      if (!response.ok) throw Error(String(response.status));
      const saved = await response.json();
      form.elements.audio_version.value = saved.version;
      cell.querySelector('audio').src = 'audio.php?f=' + encodeURIComponent(saved.file);
      cell.querySelector('.audio-meta span').textContent =
        saved.file + ' (' + saved.duration.toFixed(3) + ' ' + uiText('сек.') + ')';
      dialog.close();
    } catch (err) {
      const messages = {
        403: 'Восьты листбоксӧ выльысь.',
        404: 'Аудиофайлыс эз сюр.',
        409: 'Аудиоюӧрыс вежсьӧма. Восьты листбоксӧ выльысь.',
        422: 'Бӧрйы аудиоюӧрлысь юкӧн.',
        503: 'FFmpeg оз уджав.',
        507: 'Папкаас оз позь гижны.'
      };
      error.textContent = uiText(messages[err.message] ?? 'Эз артмы вежны аудиоюӧрсӧ.');
      if (/^\d{3}$/.test(err.message)) error.textContent += ' (' + err.message + ')';
    } finally {
      saving = false;
      draw();
    }
  };
})();
</script>
