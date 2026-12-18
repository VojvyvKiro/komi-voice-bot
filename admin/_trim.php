<dialog id="trim" aria-labelledby="trim-title">
  <h2 id="trim-title"><?=e(ui_text('Аудиоюӧр вежӧм'))?> · <span></span></h2>
  <p class="caption"></p>
  <canvas width="1080" height="240"></canvas>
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
  let context, buffer, source, cell, handle, version, request;
  let saving = false;

  document.querySelectorAll('[value="delete_audio"]').forEach(button => {
    button.disabled = false;
    button.addEventListener('click', event => {
      if (!confirm(uiText('Чышкыны аудиоюӧрсӧ? Бӧр вӧчны оз позь.'))) event.preventDefault();
    });
  });

  function stop() {
    if (source) source.stop();
    source = null;
    play.textContent = listen;
  }

  function draw() {
    const {width, height} = canvas;
    const a = start.valueAsNumber;
    const b = end.valueAsNumber;
    pen.fillStyle = '#edf1f6';
    pen.fillRect(0, 0, width, height);
    play.disabled = !buffer || saving || a < 0 || b > Number(end.max) || !(b - a >= 0.05);
    save.disabled = play.disabled || (a === 0 && b >= Number(end.max) - 0.01);
    start.disabled = end.disabled = saving || !buffer;
    cancel.disabled = saving;
    if (!buffer) return;
    const samples = buffer.getChannelData(0);
    const left = width * a / buffer.duration;
    const right = width * b / buffer.duration;
    pen.fillStyle = '#d2e6ff';
    pen.fillRect(left, 0, right - left, height);
    for (let x = 0; x < width; x++) {
      const limit = Math.floor((x + 1) * samples.length / width);
      let peak = 0;
      for (let i = Math.floor(x * samples.length / width); i < limit; i++) {
        peak = Math.max(peak, Math.abs(samples[i]));
      }
      const h = Math.max(2, peak * height);
      pen.fillStyle = x >= left && x <= right ? '#205990' : '#9aaaba';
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
  start.oninput = end.oninput = () => { stop(); draw(); };
  play.onclick = () => {
    if (source) return stop();
    context.resume();
    const node = context.createBufferSource();
    source = node;
    node.buffer = buffer;
    node.connect(context.destination);
    node.onended = () => {
      if (source === node) {
        source = null;
        play.textContent = listen;
      }
    };
    node.start(0, Number(start.value), end.value - start.value);
    play.textContent = uiText('Сувтӧдны');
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
    if (saving || !confirm(uiText('Видзны сӧмын бӧрйӧм юкӧнсӧ?'))) return;
    saving = true;
    draw();
    error.textContent = '…';
    const form = cell.closest('tr').querySelector('.review');
    const data = new FormData(form);
    data.set('action', 'trim_audio');
    data.set('audio_version', version);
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
      error.textContent = err.message === '409'
        ? uiText('Аудиоюӧрыс вежсьӧма. Восьты листбоксӧ выльысь.')
        : uiText('Эз артмы вежны аудиоюӧрсӧ.');
    } finally {
      saving = false;
      draw();
    }
  };
})();
</script>
