<dialog id="trim" aria-labelledby="trim-title">
  <h2 id="trim-title"><?=e(ui_text('Аудиоюӧр вежӧм'))?> · <span></span></h2>
  <button class="btn close-editor" type="button" aria-label="<?=e(ui_text('Пӧдлавны'))?>">×</button>
  <p class="caption"></p>
  <div class="zoom-tools">
    <button class="btn" type="button" aria-label="<?=e(ui_text('Чинтыны'))?>">−</button>
    <button class="btn" type="button" aria-label="<?=e(ui_text('Ыдждӧдны'))?>">+</button>
    <button class="btn" type="button" title="<?=e(ui_text('Ставыс'))?>">1×</button>
    <span class="scale"></span>
    <button class="btn window-play" type="button"><?=e(ui_text('Кывзыны тыдалана юкӧнсӧ'))?></button>
  </div>
  <div class="ruler" aria-hidden="true"></div>
  <div class="wave">
    <canvas width="1080" height="240"></canvas>
    <div class="playhead" hidden></div>
  </div>
  <input class="pan" type="range" min="0" step="1" value="0" aria-label="<?=e(ui_text('Аудиоюӧр кузя вуджӧм'))?>">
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
  <label class="gain"><?=e(ui_text('Горалуныс'))?>
    <input type="range" min="0" max="24" step="1" value="0">
    <span>0 dB</span>
  </label>
  <p role="alert"></p>
  <div class="tools">
    <button class="btn play"><?=e(ui_text('Кывзыны'))?></button>
    <button class="btn save"><?=e(ui_text('Видзны'))?></button>
  </div>
</dialog>
<script>
(() => {
  const dialog = document.querySelector('#trim');
  const canvas = dialog.querySelector('canvas');
  const pen = canvas.getContext('2d');
  const [start, end] = dialog.querySelectorAll('input[type=number]');
  const [play, save] = dialog.querySelectorAll('.tools button');
  const cancel = dialog.querySelector('.close-editor');
  const gain = dialog.querySelector('.gain input');
  const gainLabel = dialog.querySelector('.gain span');
  let amplifier;
  const [minus, plus, reset, preview] = dialog.querySelectorAll('.zoom-tools button');
  const scale = dialog.querySelector('.scale');
  const ruler = dialog.querySelector('.ruler');
  const pan = dialog.querySelector('.pan');
  const previewLabel = preview.textContent;
  // Viewport in milliseconds. Selection and playback stay in source time (seconds).
  let origin = 0, span = 0, total = 0, anchor = 0, pointerX = 0;
  const error = dialog.querySelector('[role=alert]');
  const listen = play.textContent;
  const mode = dialog.querySelector('select');
  const head = dialog.querySelector('.playhead');
  const timer = dialog.querySelector('output');
  let context, buffer, cell, handle, version, request, frame;
  let sources = [], playingButton;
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
    preview.textContent = previewLabel;
  }

  function draw() {
    const {width, height} = canvas;
    const a = start.valueAsNumber;
    const b = end.valueAsNumber;
    pen.fillStyle = '#edf1f6';
    pen.fillRect(0, 0, width, height);
    play.disabled = !buffer || saving || a < 0 || b > Number(end.max) || !(b > a);
    const remove = mode.value === 'remove';
    const result = remove ? Number(end.max) - (b - a) : b - a;
    if (result < 0.0499) play.disabled = true;
    const db = Number(gain.value);
    const factor = 10 ** (db / 20);
    gain.disabled = saving || !buffer;
    gainLabel.textContent = (db > 0 ? '+' : '') + db + ' dB';
    save.disabled = play.disabled || (a === 0 && b === Number(end.max) && db === 0);
    mode.disabled = !buffer || saving;
    timer.textContent = '';
    if (!play.disabled) displayTime(0, result);
    start.disabled = end.disabled = saving || !buffer;
    cancel.disabled = saving;
    minus.disabled = reset.disabled = saving || span >= total;
    plus.disabled = saving || span <= 100;
    pan.hidden = span >= total;
    pan.disabled = saving;
    preview.disabled = saving || !buffer;
    if (!buffer) {
      ruler.textContent = scale.textContent = '';
      return;
    }
    pan.max = total - span;
    pan.value = origin;
    scale.textContent = Number((total / span).toFixed(1)) + '×';
    const ticks = [];
    for (let i = 0; i <= 4; i++) {
      const label = document.createElement('span');
      label.textContent = ((origin + i * span / 4) / 1000).toFixed(3);
      ticks.push(label);
    }
    ruler.replaceChildren(...ticks);
    const samples = buffer.getChannelData(0);
    const left = width * (a * 1000 - origin) / span;
    const right = width * (b * 1000 - origin) / span;
    const first = Math.floor(origin * buffer.sampleRate / 1000);
    const last = origin + span === total ? samples.length : Math.floor((origin + span) * buffer.sampleRate / 1000);
    const stride = (last - first) / width;
    if (remove) {
      pen.fillStyle = '#d2e6ff';
      pen.fillRect(0, 0, width, height);
    }
    pen.fillStyle = remove ? '#ffe4df' : '#d2e6ff';
    pen.fillRect(left, 0, right - left, height);
    for (let x = 0; x < width; x++) {
      const limit = first + Math.floor((x + 1) * stride);
      let peak = 0;
      for (let i = first + Math.floor(x * stride); i < limit; i++) {
        peak = Math.max(peak, Math.abs(samples[i]));
      }
      const h = Math.min(height, Math.max(2, peak * height * factor));
      const selected = x >= left && x <= right;
      pen.fillStyle = selected !== remove ? '#205990' : (remove ? '#bb5044' : '#9aaaba');
      pen.fillRect(x, (height - h) / 2, 1, h);
    }
    pen.fillStyle = '#104579';
    for (const x of [left, right]) pen.fillRect(x - 4, 0, 8, height);
  }

  function setView(left, size) {
    span = Math.min(total, Math.max(100, Math.round(size)));
    origin = Math.max(0, Math.min(total - span, Math.round(left)));
    draw();
  }

  function zoom(factor, fraction) {
    if (!buffer || saving) return;
    const size = Math.min(total, Math.max(100, Math.round(span * factor)));
    const middle = (start.valueAsNumber + end.valueAsNumber) * 500;
    if (fraction === undefined && factor < 1 && (end.value - start.value) * 1000 < span && middle >= origin && middle <= origin + span) {
      setView(middle - size / 2, size);
    } else {
      setView(origin + (span - size) * (fraction ?? 0.5), size);
    }
  }

  plus.onclick = () => zoom(0.5);
  minus.onclick = () => zoom(2);
  reset.onclick = () => setView(0, total);
  pan.oninput = () => setView(Number(pan.value), span);
  canvas.addEventListener('wheel', event => {
    if (!buffer || saving || !event.deltaY) return;
    event.preventDefault();
    const box = canvas.getBoundingClientRect();
    zoom(event.deltaY < 0 ? 0.5 : 2, (event.clientX - box.left) / box.width);
  }, {passive:false});

  function move(event) {
    if (!buffer || saving || !event.isPrimary) return;
    const box = canvas.getBoundingClientRect();
    const fraction = Math.min(1, Math.max(0, (event.clientX - box.left) / box.width));
    const time = Math.round(origin + fraction * span);
    if (event.type === 'pointerdown') {
      if (event.button !== 0) return;
      canvas.setPointerCapture(event.pointerId);
      stop();
      pointerX = event.clientX;
      anchor = time;
      const a = Math.abs(time - start.value * 1000);
      const b = Math.abs(time - end.value * 1000);
      handle = Math.min(a, b) * box.width / span <= 10 ? (a <= b ? start : end) : null;
      return;
    }
    if (!canvas.hasPointerCapture(event.pointerId)) return;
    if (!handle && Math.abs(event.clientX - pointerX) < 2) {
      if (event.type !== 'pointerup') return;
      handle = Math.abs(time - start.value * 1000) <= Math.abs(time - end.value * 1000) ? start : end;
    }
    if (handle === start) {
      start.value = Math.max(0, Math.min(time, Math.round(end.value * 1000) - 1)) / 1000;
    } else if (handle === end) {
      end.value = Math.min(total, Math.max(time, Math.round(start.value * 1000) + 1)) / 1000;
    } else {
      start.value = Math.min(anchor, time) / 1000;
      end.value = Math.max(anchor, time) / 1000;
    }
    draw();
  }
  canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = move;
  mode.onchange = start.oninput = end.oninput = () => {
    stop();
    error.textContent = '';
    draw();
  };
  gain.oninput = () => {
    const factor = 10 ** (Number(gain.value) / 20);
    amplifier.gain.setTargetAtTime(factor, context.currentTime, 0.01);
    draw();
  };

  play.onclick = () => playRanges(segments(), play);
  preview.onclick = () => playRanges([[origin / 1000, (origin + span) / 1000]], preview);

  function playRanges(ranges, button) {
    if (sources.length) {
      const same = button === playingButton;
      stop();
      draw();
      if (same) return;
    }
    playingButton = button;
    context.resume();
    const began = context.currentTime;
    let length = 0;
    for (const [from, to] of ranges) {
      const node = context.createBufferSource();
      node.buffer = buffer;
      node.connect(amplifier);
      node.start(began + length, from, to - from);
      sources.push(node);
      length += to - from;
    }
    sources.at(-1).onended = () => {
      stop();
      displayTime(length, length);
    };
    button.textContent = uiText('Сувтӧдны');
    head.hidden = false;
    function tick() {
      const elapsed = Math.min(length, context.currentTime - began);
      let offset = elapsed;
      for (const [from, to] of ranges) {
        if (offset < to - from || to === ranges.at(-1)[1]) {
          const position = (from + offset) * 1000;
          if (position < origin || position > origin + span) {
            setView(position - span * 0.1, span);
          }
          head.style.left = (100 * (position - origin) / span) + '%';
          break;
        }
        offset -= to - from;
      }
      displayTime(elapsed, length);
      frame = requestAnimationFrame(tick);
    }
    tick();
  }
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
    gain.value = 0;
    start.value = end.value = '';
    buffer = null;
    origin = span = total = 0;
    draw();
    dialog.showModal();
    request = new AbortController();
    const {signal} = request;
    try {
      if (!context) {
        context = new AudioContext();
        amplifier = context.createGain();
        const limiter = context.createDynamicsCompressor();
        limiter.threshold.value = -1;
        limiter.knee.value = 0;
        limiter.ratio.value = 20;
        limiter.attack.value = 0.001;
        limiter.release.value = 0.05;
        amplifier.connect(limiter);
        limiter.connect(context.destination);
      }
      amplifier.gain.cancelScheduledValues(context.currentTime);
      amplifier.gain.value = 1;
      const response = await fetch(audio.src, {signal});
      if (!response.ok) throw Error();
      const decoded = await context.decodeAudioData(await response.arrayBuffer());
      if (signal.aborted) return;
      buffer = decoded;
      span = total = Math.round(decoded.duration * 1000);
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
    const full = start.valueAsNumber === 0 && end.valueAsNumber === Number(end.max);
    let question = full ? 'Видзны аудиоюӧрсӧ?' : 'Видзны сӧмын бӧрйӧм юкӧнсӧ?';
    if (mode.value === 'remove') question = 'Чышкыны бӧрйӧм юкӧнсӧ?';
    if (saving || !confirm(uiText(question))) return;
    saving = true;
    draw();
    error.textContent = '…';
    const form = cell.closest('tr').querySelector('.review');
    const data = new FormData(form);
    data.set('action', 'trim_audio');
    data.set('audio_version', version);
    data.set('mode', mode.value);
    data.set('gain_db', gain.value);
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
