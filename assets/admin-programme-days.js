/* Programme days: form-only operations, with the existing authenticated media uploader. */
(function () {
  'use strict';
  function initialize(editor) {
    if (editor.dataset.programmeDaysReady) return;
    editor.dataset.programmeDaysReady = '1';
    var scope = editor.closest('[data-programme-days-scope]') || editor.parentElement;
    var normal = scope && scope.querySelector('[data-programme-days-normal]');
    var cards = editor.querySelector('[data-programme-days-cards]');
    var list = editor.querySelector('[data-programme-days-list]');
    var template = editor.querySelector('template[data-programme-days-template]');
    var status = editor.querySelector('[data-programme-days-status]');
    var form = editor.closest('form'), removed = [], busy = 0;
    var rows = function () { return Array.from(list.children).filter(function (row) { return row.hasAttribute('data-programme-day'); }); };
    var active = function () { return !!editor.querySelector('input[name="programme_days[enabled]"][value="1"]:checked'); };
    function message(text, error) {
      status.textContent = text; status.hidden = !text;
      status.classList.toggle('is-error', !!error);
    }
    function notify() { editor.dispatchEvent(new Event('input', { bubbles: true })); }
    function refresh() {
      var days = rows();
      days.forEach(function (row, index) {
        row.querySelector('[data-programme-day-number]').textContent = 'День ' + (index + 1);
        row.setAttribute('aria-label', 'День ' + (index + 1));
        row.querySelectorAll('[data-programme-field]').forEach(function (input) {
          input.name = 'programme_days[days][' + index + '][' + input.getAttribute('data-programme-field') + ']';
        });
        row.querySelector('[data-programme-action="up"]').disabled = index === 0;
        row.querySelector('[data-programme-action="down"]').disabled = index === days.length - 1;
        row.querySelector('[data-programme-action="remove"]').disabled = !!row.querySelector('[data-programme-photo][aria-busy="true"]');
      });
      editor.querySelector('[data-programme-days-count]').textContent = days.length + ' / 30';
      editor.querySelector('[data-programme-days-empty]').hidden = days.length !== 0;
      editor.querySelector('[data-programme-action="add"]').disabled = days.length >= 30;
      editor.querySelector('[data-programme-action="undo"]').hidden = removed.length === 0;
      if (days.length > 30) message('Оставьте не больше 30 дней перед сохранением.', true);
    }
    function add(focus) {
      if (rows().length >= 30) { message('В программе может быть до 30 дней.', true); return; }
      var fragment = template.content.cloneNode(true), row = fragment.querySelector('[data-programme-day]');
      list.appendChild(fragment); refresh();
      var title = row.querySelector('[data-programme-field="title"]');
      title.value = 'День ' + rows().length;
      if (focus) title.focus();
      notify();
    }
    function mode() {
      var on = active();
      cards.hidden = !on;
      if (normal) normal.hidden = on;
      // Fields remain successful form controls in both modes.
      if (on && rows().length === 0) add(false);
    }
    function safeUrl(value) {
      value = value.trim();
      if (!value || /[\u0000-\u0020<>"'\\]/.test(value)) return '';
      if (/^\/(?!\/)/.test(value)) return value;
      try { var url = new URL(value); return /^(https?:)$/.test(url.protocol) && !url.username && !url.password ? value : ''; }
      catch (error) { return ''; }
    }
    function preview(photo) {
      var image = photo.querySelector('[data-programme-photo-preview]'), empty = photo.querySelector('[data-programme-photo-empty]');
      var value = photo.querySelector('[data-programme-photo-url]').value;
      var url = safeUrl(value === photo.getAttribute('data-programme-source-url') ? photo.getAttribute('data-programme-preview-url') || value : value);
      image.hidden = !url; empty.hidden = !!url;
      empty.textContent = url ? '' : 'Изображение не выбрано';
      if (url) image.setAttribute('src', url); else image.removeAttribute('src');
    }
    function upload(photo, fileInput) {
      var chosen = fileInput.files && fileInput.files[0];
      if (!chosen || photo.getAttribute('aria-busy') === 'true') return;
      var csrf = form && form.querySelector('input[name="csrf"]');
      if (!csrf) { message('Обновите страницу и попробуйте загрузить фото ещё раз.', true); return; }
      var input = photo.querySelector('[data-programme-photo-url]'), clear = photo.querySelector('[data-programme-action="photo-clear"]');
      var wasReadonly = input.readOnly, wasDisabled = fileInput.disabled;
      var data = new FormData(); data.append('file', chosen); data.append('csrf', csrf.value);
      busy++; photo.setAttribute('aria-busy', 'true'); editor.setAttribute('aria-busy', 'true');
      input.readOnly = true; fileInput.disabled = true; clear.disabled = true; fileInput.value = '';
      refresh(); message('Загружаем фото…');
      fetch('/site-admin?tab=media&action=upload', { method: 'POST', credentials: 'same-origin', body: data })
        .then(function (response) {
          return response.json().then(function (data) {
            if (!response.ok || !data.url || !safeUrl(data.url)) throw new Error(data.error || 'Не удалось загрузить фото.');
            return data.url;
          });
        }).then(function (url) {
          input.value = url; preview(photo); notify(); message('Фото загружено. Сохраните тур, чтобы применить изменения.');
        }).catch(function (error) { message(error.message || 'Не удалось загрузить фото. Попробуйте ещё раз.', true); })
        .finally(function () {
          busy--; photo.removeAttribute('aria-busy'); if (!busy) editor.removeAttribute('aria-busy');
          input.readOnly = wasReadonly; fileInput.disabled = wasDisabled; clear.disabled = false; refresh();
        });
    }
    editor.addEventListener('click', function (event) {
      var button = event.target.closest('button[data-programme-action]');
      if (!button || !editor.contains(button)) return;
      event.preventDefault();
      var action = button.getAttribute('data-programme-action'), row = button.closest('[data-programme-day]');
      if (action === 'add') { add(true); message('День добавлен.'); }
      else if (action === 'undo') {
        var saved = removed.pop(); if (!saved) return;
        list.insertBefore(saved.row, rows()[saved.index] || null); refresh();
        saved.row.querySelector('[data-programme-field="title"]').focus(); notify();
        message(rows().length > 30 ? 'День восстановлен. Оставьте не больше 30 дней перед сохранением.' : 'Удалённый день восстановлен.', rows().length > 30);
      } else if (action === 'remove' && row) {
        if (row.querySelector('[data-programme-photo][aria-busy="true"]')) { message('Дождитесь загрузки фото этого дня.', true); return; }
        removed.push({ row: row, index: rows().indexOf(row) }); row.remove(); refresh(); notify();
        message('День удалён. До сохранения можно отменить удаление.');
      } else if (action === 'up' && row && row.previousElementSibling) {
        list.insertBefore(row, row.previousElementSibling); refresh(); notify();
      } else if (action === 'down' && row && row.nextElementSibling) {
        list.insertBefore(row.nextElementSibling, row); refresh(); notify();
      } else if (action === 'photo-clear') {
        var photo = button.closest('[data-programme-photo]');
        photo.querySelector('[data-programme-photo-url]').value = ''; preview(photo); notify();
      }
    });
    editor.addEventListener('change', function (event) {
      if (event.target.matches('input[name="programme_days[enabled]"]')) { mode(); notify(); }
      else if (event.target.matches('[data-programme-upload]')) upload(event.target.closest('[data-programme-photo]'), event.target);
      else if (event.target.matches('[data-programme-photo-url]')) preview(event.target.closest('[data-programme-photo]'));
    });
    editor.addEventListener('input', function (event) {
      if (event.target.matches('[data-programme-photo-url]')) preview(event.target.closest('[data-programme-photo]'));
    });
    editor.addEventListener('error', function (event) {
      if (!event.target.matches('[data-programme-photo-preview]')) return;
      var empty = event.target.closest('[data-programme-photo]').querySelector('[data-programme-photo-empty]');
      event.target.hidden = true; empty.hidden = false; empty.textContent = 'Предпросмотр недоступен. Ссылка сохранена.';
    }, true);
    if (form) form.addEventListener('submit', function (event) {
      var error = '';
      if (busy) error = 'Дождитесь окончания загрузки фото перед сохранением.';
      else if (rows().length > 30) error = 'Оставьте не больше 30 дней перед сохранением.';
      else if (active() && (!rows().length || rows().some(function (row) {
        if (!Array.from(row.querySelectorAll('[data-programme-field]')).some(function (field) { return field.value.trim() !== ''; })) return false;
        return !['image1', 'image2', 'image3'].some(function (field) {
          var input = row.querySelector('[data-programme-field="' + field + '"]');
          return input && input.value.trim() !== '';
        });
      }))) error = 'Добавьте подробное изображение для каждого дня.';
      if (error) { event.preventDefault(); message(error, true); status.scrollIntoView && status.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
    }, true);
    editor.querySelectorAll('[data-programme-photo]').forEach(preview);
    refresh(); mode();
  }
  function start() { document.querySelectorAll('[data-programme-days-editor]').forEach(initialize); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
})();
