/* Редактор описаний. История каждого поля и панели инструментов не попадают в HTML. */
(function () {
  'use strict';
  window.admRichText = function (wrapper, upload) {
    var editor = wrapper.querySelector('.wys'), source = wrapper.querySelector('textarea');
    var file = wrapper.querySelector('input[type=file]'), form = wrapper.closest('form');
    var selected = null, range = null, sourceMode = false, busy = false, replaceTarget = null;
    var tableTools = null, history = [], historyIndex = -1, restoring = false, lastGroup = '', lastChange = 0;
    var panel = document.createElement('div');
    panel.className = 'wys-image-tools'; panel.hidden = true;
    panel.setAttribute('role', 'group'); panel.setAttribute('aria-label', 'Настройки фотографии');
    panel.innerHTML = '<strong>Фотография</strong><label class="wys-image-size">Ширина, % <input type="range" min="10" max="100" step="1" aria-label="Ширина фотографии"><input type="number" min="10" max="100" step="1" aria-label="Ширина фотографии в процентах"></label>' +
      '<label class="wys-image-alt">Описание фото<input type="text" maxlength="300" placeholder="Что изображено на фотографии"></label>' +
      '<div class="wys-image-actions"><button type="button" data-image-action="replace">Заменить фото файлом</button><button type="button" data-image-action="replace-url">Заменить по адресу</button><button type="button" data-image-action="delete">Удалить из описания</button><button type="button" data-image-action="close" aria-label="Закрыть настройки фотографии">×</button></div>';
    editor.before(panel);
    var slider = panel.querySelector('input[type=range]'), size = panel.querySelector('input[type=number]'), alt = panel.querySelector('input[type=text]');
    var help = document.createElement('p'); help.className = 'wys-image-help';
    help.textContent = 'Выделите текст для форматирования. Нажмите на ячейку таблицы или фотографию, чтобы открыть их настройки. «Картинка» добавляет новое фото; для замены выберите имеющееся и нажмите «Заменить фото файлом» или «Заменить по адресу». Отмена: Ctrl/⌘ Z, повтор: Ctrl/⌘ Shift Z.';
    panel.before(help);
    var status = document.createElement('p'); status.className = 'wys-image-status'; status.hidden = true;
    status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite'); help.after(status);
    // A broken source URL still leaves a real image in the saved description.
    // Every image can be selected without finding or clicking its preview.
    var picker = document.createElement('label'); picker.className = 'wys-image-picker';
    var photoSelect = document.createElement('select'); photoSelect.setAttribute('aria-label', 'Фото в разделе');
    picker.appendChild(document.createTextNode('Фото в разделе ')); picker.appendChild(photoSelect);
    var pickerHint = document.createElement('small');
    pickerHint.textContent = ' Можно выбрать и заменить или удалить фото, даже если его превью не загрузилось.';
    picker.appendChild(pickerHint); status.after(picker);

    function refreshPhotos() {
      var images = Array.from(editor.querySelectorAll('img'));
      picker.hidden = sourceMode || images.length === 0;
      photoSelect.disabled = busy || sourceMode;
      photoSelect.replaceChildren();
      var empty = document.createElement('option'); empty.value = ''; empty.textContent = 'Выберите фото (' + images.length + ')'; photoSelect.appendChild(empty);
      images.forEach(function (image, index) {
        var option = document.createElement('option'); option.value = String(index);
        option.textContent = 'Фото ' + (index + 1) + (index === 0 ? ' — первое' : '') + (image.alt ? ': ' + image.alt : '');
        photoSelect.appendChild(option);
      });
      photoSelect.value = selected && images.includes(selected) ? String(images.indexOf(selected)) : '';
    }
    photoSelect.addEventListener('change', function () {
      if (busy || sourceMode) return;
      var image = photoSelect.value === '' ? null : editor.querySelectorAll('img')[Number(photoSelect.value)];
      if (image) select(image); else deselect();
    });

    function html() {
      var clone = editor.cloneNode(true);
      clone.querySelectorAll('[data-adm-image-selected],[data-adm-cell-selected]').forEach(function (node) { node.removeAttribute('data-adm-image-selected'); node.removeAttribute('data-adm-cell-selected'); });
      if (tableTools) tableTools.cleanup(clone);
      return clone.innerHTML;
    }
    function sync() { if (!sourceMode) source.value = html(); }
    function changed(group) { sync(); record(group || ''); editor.dispatchEvent(new Event('input', { bubbles: true })); }
    function message(text, error) { status.textContent = text; status.hidden = !text; status.classList.toggle('is-error', !!error); }
    function remember() {
      var selection = window.getSelection();
      if (selection.rangeCount && editor.contains(selection.getRangeAt(0).commonAncestorContainer)) range = selection.getRangeAt(0).cloneRange();
    }
    function restore() {
      editor.focus();
      if (!range || !editor.contains(range.commonAncestorContainer)) { range = document.createRange(); range.selectNodeContents(editor); range.collapse(false); }
      var selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range);
    }
    function path(node) {
      var steps = [];
      while (node && node !== editor) { if (!node.parentNode) return null; steps.unshift(Array.prototype.indexOf.call(node.parentNode.childNodes, node)); node = node.parentNode; }
      return node === editor ? steps : null;
    }
    function bookmark() {
      if (sourceMode) return { sourceStart: source.selectionStart, sourceEnd: source.selectionEnd };
      remember();
      if (!range || !editor.contains(range.commonAncestorContainer)) return null;
      return { start: path(range.startContainer), startOffset: range.startOffset, end: path(range.endContainer), endOffset: range.endOffset };
    }
    function restoreBookmark(mark) {
      if (sourceMode) { source.focus(); if (mark && typeof mark.sourceStart === 'number') source.setSelectionRange(mark.sourceStart, mark.sourceEnd); return; }
      function nodeAt(steps) { var node = editor; for (var i = 0; steps && i < steps.length; i++) { node = node.childNodes[steps[i]]; if (!node) return null; } return node; }
      var start = mark && Array.isArray(mark.start) ? nodeAt(mark.start) : null;
      var end = mark && Array.isArray(mark.end) ? nodeAt(mark.end) : null;
      range = document.createRange();
      if (start && end) {
        var maxStart = start.nodeType === 3 ? start.length : start.childNodes.length;
        var maxEnd = end.nodeType === 3 ? end.length : end.childNodes.length;
        try { range.setStart(start, Math.min(mark.startOffset, maxStart)); range.setEnd(end, Math.min(mark.endOffset, maxEnd)); }
        catch (error) { range.selectNodeContents(editor); range.collapse(false); }
      } else { range.selectNodeContents(editor); range.collapse(false); }
      restore();
    }
    function controls() {
      refreshPhotos();
      wrapper.querySelectorAll('.tb [data-c]').forEach(function (button) {
        var command = button.getAttribute('data-c');
        button.disabled = busy || (command === 'undo' ? historyIndex <= 0 : command === 'redo' ? historyIndex >= history.length - 1 : sourceMode && command !== 'src');
      });
      wrapper.querySelectorAll('[data-wys-color],[data-wys-color-hex]').forEach(function (input) { input.disabled = busy || sourceMode; });
    }
    function beforeAction() {
      var current = sourceMode ? source.value : html();
      if (history[historyIndex] && history[historyIndex].html === current) history[historyIndex].selection = bookmark();
      lastGroup = '';
    }
    function record(group) {
      if (restoring) return;
      var value = sourceMode ? source.value : html(), selection = bookmark(), now = Date.now();
      if (history[historyIndex] && history[historyIndex].html === value) { history[historyIndex].selection = selection; controls(); return; }
      var combine = group && group === lastGroup && now - lastChange < 800 && historyIndex === history.length - 1 && historyIndex > 0;
      history = history.slice(0, historyIndex + 1);
      if (combine) history[historyIndex] = { html: value, selection: selection };
      else { history.push({ html: value, selection: selection }); historyIndex++; }
      var bytes = history.reduce(function (total, state) { return total + state.html.length * 2; }, 0);
      while (history.length > 2 && (history.length > 100 || bytes > 4 * 1024 * 1024)) { bytes -= history.shift().html.length * 2; historyIndex--; }
      lastGroup = group; lastChange = now; controls();
    }
    function travel(direction) {
      if (busy) return;
      record('');
      var next = historyIndex + direction;
      if (next < 0 || next >= history.length) return;
      restoring = true; deselect(); if (tableTools) tableTools.clear();
      historyIndex = next; var state = history[next];
      editor.innerHTML = state.html; source.value = state.html; range = null;
      if (!sourceMode) { state.html = html(); source.value = state.html; }
      restoreBookmark(state.selection); editor.dispatchEvent(new Event('input', { bubbles: true }));
      restoring = false; lastGroup = ''; controls();
      message(direction < 0 ? 'Действие отменено.' : 'Действие повторено.');
    }
    function historyKey(event) {
      if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
      var key = event.code === 'KeyZ' ? 'z' : event.code === 'KeyY' ? 'y' : event.key.toLowerCase();
      if (key === 'z' || key === 'y') { event.preventDefault(); event.stopPropagation(); travel(key === 'y' || event.shiftKey ? 1 : -1); }
    }
    function deselect() { if (selected) selected.removeAttribute('data-adm-image-selected'); selected = null; panel.hidden = true; photoSelect.value = ''; }
    function select(image) {
      if (tableTools) tableTools.clear();
      document.querySelectorAll('[data-adm-image-selected]').forEach(function (other) { other.removeAttribute('data-adm-image-selected'); });
      deselect(); selected = image; image.setAttribute('data-adm-image-selected', ''); panel.hidden = false;
      var percent = /^(\d+(?:\.\d+)?)%$/.exec(image.style.width);
      var width = percent ? Number(percent[1]) : image.getBoundingClientRect().width / Math.max(1, editor.clientWidth - 32) * 100;
      slider.value = size.value = String(Math.max(10, Math.min(100, Math.round(width || 100)))); alt.value = image.alt || '';
      range = document.createRange(); range.selectNode(image);
      var selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range);
      refreshPhotos();
    }
    function noPhotoMarker() {
      if (!editor.querySelector('img') && !editor.querySelector('.tour-no-section-photo')) {
        var marker = document.createElement('span'); marker.className = 'tour-no-section-photo'; editor.appendChild(marker);
      }
    }
    function removePhoto() {
      if (!selected || busy) return;
      beforeAction();
      var image = selected, parent = image.parentElement;
      range = document.createRange(); range.setStartBefore(image); range.collapse(true);
      deselect(); image.remove();
      if (parent !== editor && /^(FIGURE|A|P)$/.test(parent.tagName) && !parent.textContent.trim() && !parent.querySelector('img,iframe,table')) parent.remove();
      noPhotoMarker(); changed(); message('Фотография удалена из описания. Галерея тура не изменена.');
    }
    function resize(value) {
      if (!selected || busy || !Number.isFinite(Number(value)) || value === '') return;
      var percent = Math.max(10, Math.min(100, Math.round(Number(value))));
      selected.style.width = percent + '%'; selected.style.height = 'auto'; selected.style.maxWidth = '100%';
      selected.style.display = 'block';
      selected.removeAttribute('width'); selected.removeAttribute('height'); slider.value = size.value = String(percent); changed('image-size');
    }
    function validUrl(value) { return /^(?:\/(?!\/)|https?:\/\/)[^\s<>]+$/i.test(value); }
    function insert(url, target) {
      if (!validUrl(url)) { message('Укажите адрес изображения, начинающийся с https:// или /.', true); return; }
      beforeAction();
      editor.querySelectorAll('.tour-no-section-photo').forEach(function (marker) { marker.remove(); });
      var replacing = target && editor.contains(target);
      if (replacing) { target.src = url; select(target); }
      else {
        if (selected && range) range.collapse(false);
        deselect(); restore(); var image = document.createElement('img'); image.src = url; image.alt = '';
        image.style.width = '100%'; image.style.height = 'auto'; image.style.maxWidth = '100%'; image.style.display = 'block';
        // insertHTML сохраняет позицию курсора и обычную историю отмены браузера.
        document.execCommand('insertHTML', false, image.outerHTML);
        var selection = window.getSelection(), node = selection.anchorNode;
        var inserted = node && node.nodeType === 1 ? node.childNodes[Math.max(0, selection.anchorOffset - 1)] : null;
        if (inserted && inserted.nodeName === 'IMG') select(inserted);
        remember();
      }
      changed(); message(replacing ? 'Фотография заменена в описании. Галерея тура не изменена. Сохраните изменения тура.' : 'Фотография добавлена. Сохраните изменения тура.');
    }
    function choose(target) { if (busy || sourceMode) return; remember(); replaceTarget = target || null; file.click(); }
    function loading(on) {
      busy = on; wrapper.toggleAttribute('aria-busy', on);
      wrapper.querySelectorAll('.tb button, .wys-image-tools button, .wys-image-tools input').forEach(function (control) { control.disabled = on; });
      if (tableTools) tableTools.setBusy(on);
      controls();
    }
    slider.addEventListener('pointerdown', beforeAction);
    size.addEventListener('focus', beforeAction);
    alt.addEventListener('focus', beforeAction);
    slider.addEventListener('input', function () { resize(slider.value); });
    size.addEventListener('change', function () { resize(size.value); });
    alt.addEventListener('input', function () { if (selected) { selected.alt = alt.value; changed('image-alt'); } });
    panel.addEventListener('click', function (event) {
      var button = event.target.closest('button'); if (!button) return;
      var action = button.getAttribute('data-image-action');
      if (action === 'delete') removePhoto();
      else if (action === 'replace') choose(selected);
      else if (action === 'replace-url' && selected) { var url = prompt('Новый адрес фотографии (https://… или /…)', selected.getAttribute('src') || ''); if (url) insert(url.trim(), selected); }
      else { deselect(); editor.focus(); }
    });
    editor.addEventListener('click', function (event) { if (event.target.tagName === 'IMG') { event.preventDefault(); select(event.target); } else deselect(); });
    editor.addEventListener('keydown', function (event) {
      historyKey(event); if (event.defaultPrevented) return;
      if (!selected) return;
      var selection = window.getSelection(), current = selection.rangeCount ? selection.getRangeAt(0) : null;
      if ((event.key === 'Delete' || event.key === 'Backspace') && current && current.startContainer === selected.parentNode && current.endOffset === current.startOffset + 1 && current.startContainer.childNodes[current.startOffset] === selected) { event.preventDefault(); removePhoto(); }
      else if (/^(Escape|Arrow)/.test(event.key)) deselect();
    });
    editor.addEventListener('beforeinput', function (event) {
      if (event.inputType === 'historyUndo' || event.inputType === 'historyRedo') { event.preventDefault(); travel(event.inputType === 'historyUndo' ? -1 : 1); return; }
      var current = history[historyIndex]; if (current && current.html === html()) current.selection = bookmark();
    });
    editor.addEventListener('input', function (event) {
      if (selected && !editor.contains(selected)) deselect();
      sync();
      var type = event.inputType || '';
      record(/^(insertText|insertCompositionText|deleteContentBackward|deleteContentForward)$/.test(type) ? 'typing:' + type : '');
      if (tableTools && !restoring) tableTools.refresh();
    });
    editor.addEventListener('blur', sync);
    source.addEventListener('keydown', historyKey);
    source.addEventListener('beforeinput', function () { if (sourceMode && history[historyIndex]) history[historyIndex].selection = bookmark(); });
    source.addEventListener('input', function () { if (sourceMode) { record('source-typing'); wrapper.dispatchEvent(new Event('input', { bubbles: true })); } });
    document.addEventListener('selectionchange', remember);
    wrapper.querySelectorAll('.tb button').forEach(function (button) {
      button.type = 'button'; button.addEventListener('mousedown', function (event) { event.preventDefault(); remember(); });
      button.addEventListener('click', function () {
        var command = button.getAttribute('data-c'), value = button.getAttribute('data-v');
        if (command === 'undo' || command === 'redo') { travel(command === 'undo' ? -1 : 1); return; }
        if (command === 'src') {
          beforeAction();
          if (!sourceMode) { sync(); deselect(); if (tableTools) tableTools.clear(); source.value = html(); }
          else { editor.innerHTML = source.value; range = null; }
          sourceMode = !sourceMode; source.style.display = sourceMode ? 'block' : 'none'; editor.style.display = sourceMode ? 'none' : 'block'; help.hidden = sourceMode;
          button.setAttribute('aria-pressed', String(sourceMode));
          if (tableTools) tableTools.setSourceMode(sourceMode);
          record(''); controls(); return;
        }
        if (sourceMode) return;
        if (command === 'table') { if (tableTools) tableTools.openInsert(); else message('Не удалось загрузить инструменты таблицы. Обновите страницу.', true); return; }
        if (command === 'img') { choose(null); return; }
        if (command === 'imgurl') { var url = prompt('Адрес картинки (https://… или /…)'); if (url) insert(url.trim(), null); return; }
        restore(); beforeAction(); deselect();
        if (command === 'link') { var link = prompt('Адрес ссылки (https://…)'); if (link) document.execCommand('createLink', false, link); }
        else document.execCommand(command, false, value || null);
        remember(); changed();
      });
    });
    wrapper.querySelectorAll('[data-wys-color]').forEach(function (input) {
      var hex = wrapper.querySelector('[data-wys-color-hex="' + input.getAttribute('data-wys-color') + '"]');
      input.addEventListener('pointerdown', function () { remember(); beforeAction(); });
      input.addEventListener('focus', remember);
      function color() {
        if (busy || sourceMode || !/^#[0-9a-f]{6}$/i.test(input.value)) return;
        restore(); deselect();
        document.execCommand('styleWithCSS', false, true);
        document.execCommand(input.getAttribute('data-wys-color'), false, input.value);
        if (hex) hex.value = input.value;
        remember(); changed('color:' + input.getAttribute('data-wys-color'));
      }
      input.addEventListener('input', color); input.addEventListener('change', color);
      if (hex) {
        var hexPending = false;
        hex.addEventListener('pointerdown', function () { remember(); beforeAction(); });
        hex.addEventListener('input', function () { hexPending = true; });
        function applyHex(event) {
          if (event && event.type === 'blur' && !hexPending) return;
          hexPending = false;
          if (!/^#[0-9a-f]{6}$/i.test(hex.value.trim())) { hex.value = input.value; message('Введите цвет в формате #2255AA.', true); return; }
          input.value = hex.value.trim(); color();
        }
        hex.addEventListener('change', applyHex); hex.addEventListener('blur', applyHex);
        hex.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); applyHex(); } });
      }
    });
    file.addEventListener('change', function () {
      var chosen = file.files[0], target = replaceTarget; file.value = ''; replaceTarget = null;
      if (!chosen) return;
      if (!/\.(jpe?g|png|webp|gif)$/i.test(chosen.name) || chosen.size > 8 * 1024 * 1024) { message('Выберите JPEG, PNG, WebP или GIF размером до 8 МБ.', true); return; }
      loading(true); message('Загружаем фотографию…');
      upload(chosen, function (url) { loading(false); insert(url, target); }, function (error) { loading(false); message(error || 'Не удалось загрузить фотографию. Попробуйте ещё раз.', true); });
    });
    if (form) form.addEventListener('submit', function (event) {
      if (busy) { event.preventDefault(); message('Дождитесь завершения загрузки фотографии.', true); return; }
      sync();
    });
    if (window.admTableEditor) tableTools = window.admTableEditor(wrapper, { editor: editor, remember: remember, restore: restore, changed: changed, message: message, isSourceMode: function () { return sourceMode; }, beforeAction: beforeAction });
    record('');
  };
})();
