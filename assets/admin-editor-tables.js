/* Редактирование таблиц. Сетка учитывает объединения; служебная панель не входит в HTML. */
(function () {
  'use strict';

  function tableGrid(table) {
    var rows = Array.from(table.rows), slots = rows.map(function () { return []; }), cells = [], width = 0;
    rows.forEach(function (row, y) {
      var groupEnd = y + 1, x = 0;
      while (groupEnd < rows.length && rows[groupEnd].parentNode === row.parentNode) groupEnd++;
      Array.from(row.cells).forEach(function (cell) {
        var cols = Math.max(1, cell.colSpan), rawRows = cell.rowSpan;
        var count = rawRows === 0 ? groupEnd - y : Math.min(Math.max(1, rawRows), groupEnd - y);
        // Не перезаписываем ячейку, пришедшую из предыдущей строки через rowspan.
        while (true) {
          var free = true;
          for (var dx = 0; dx < cols; dx++) if (slots[y][x + dx]) { x += dx + 1; free = false; break; }
          if (free) break;
        }
        var item = { cell: cell, row: y, col: x, rowspan: count, colspan: cols, group: row.parentNode };
        cells.push(item);
        for (var dy = 0; dy < count; dy++) for (var c = 0; c < cols; c++) slots[y + dy][x + c] = item;
        x += cols; width = Math.max(width, x);
      });
    });
    return { table: table, rows: rows, slots: slots, cells: cells, width: width, height: rows.length };
  }

  function setSpan(cell, name, count) {
    if (count === 1) cell.removeAttribute(name); else cell.setAttribute(name, String(count));
  }

  function blankCell(template) {
    var cell = document.createElement(template ? template.tagName.toLowerCase() : 'td');
    if (template) {
      ['class', 'style', 'align', 'valign', 'bgcolor'].forEach(function (name) {
        if (template.hasAttribute(name)) cell.setAttribute(name, template.getAttribute(name));
      });
      if (template.colSpan > 1) { cell.style.removeProperty('width'); cell.removeAttribute('width'); }
    }
    cell.appendChild(document.createElement('br'));
    return cell;
  }

  function insertAtColumn(row, cell, col, grid) {
    var next = grid.cells.find(function (item) { return item.cell.parentNode === row && item.col > col; });
    row.insertBefore(cell, next ? next.cell : null);
  }

  function fillGridGaps(grid) {
    // Старые HTML-таблицы иногда не содержат последней пустой ячейки строки.
    // Явные пустые ячейки сохраняют логические позиции при добавлении столбца.
    grid.rows.forEach(function (row, r) {
      for (var c = 0; c < grid.width; c++) if (!grid.slots[r][c]) {
        var adjacent = grid.slots[r][Math.max(0, c - 1)];
        insertAtColumn(row, blankCell(adjacent ? adjacent.cell : null), c, grid);
      }
    });
    return tableGrid(grid.table);
  }

  function addRow(grid, item, after) {
    var index = item.row + (after ? item.rowspan : 0), group = item.group;
    var row = document.createElement('tr'), occupied = [];
    grid.cells.forEach(function (other) {
      var span = other.cell.rowSpan;
      if (other.group === group && other.row < index && (span === 0 || other.row + span > index)) {
        if (span !== 0) setSpan(other.cell, 'rowspan', other.rowspan + 1);
        for (var c = other.col; c < other.col + other.colspan; c++) occupied[c] = true;
      }
    });
    for (var c = 0; c < grid.width; c++) if (!occupied[c]) {
      var template = grid.slots[Math.min(index, grid.height - 1)][c];
      row.appendChild(blankCell(template ? template.cell : item.cell));
    }
    var next = grid.rows[index];
    group.insertBefore(row, next && next.parentNode === group ? next : null);
    var result = tableGrid(grid.table);
    return (result.slots[index] && result.slots[index][item.col] || {}).cell || row.cells[0] || item.cell;
  }

  function removeRow(grid, item) {
    var index = item.row, row = grid.rows[index], nextRow = grid.rows[index + 1];
    if (grid.height === 1) { grid.table.remove(); return null; }
    grid.cells.forEach(function (other) {
      if (other.row < index && other.row + other.rowspan > index) {
        if (other.cell.rowSpan !== 0) setSpan(other.cell, 'rowspan', other.rowspan - 1);
      } else if (other.row === index && other.rowspan > 1 && nextRow && nextRow.parentNode === other.group) {
        // Текст начала объединённой ячейки переносится в следующую строку вместе с самой ячейкой.
        if (other.cell.rowSpan !== 0) setSpan(other.cell, 'rowspan', other.rowspan - 1);
        insertAtColumn(nextRow, other.cell, other.col, grid);
      }
    });
    row.remove();
    var result = tableGrid(grid.table), targetRow = result.slots[Math.min(index, result.height - 1)];
    return targetRow && (targetRow[item.col] || targetRow[0] || {}).cell;
  }

  function addColumn(grid, item, after) {
    var index = item.col + (after ? item.colspan : 0), occupied = [];
    grid.cells.forEach(function (other) {
      if (other.col < index && other.col + other.colspan > index) {
        setSpan(other.cell, 'colspan', other.colspan + 1);
        for (var r = other.row; r < other.row + other.rowspan; r++) occupied[r] = true;
      }
    });
    grid.rows.forEach(function (row, r) {
      if (occupied[r]) return;
      var template = grid.slots[r][Math.min(index, grid.width - 1)], cell = blankCell(template ? template.cell : item.cell);
      var next = grid.cells.find(function (other) { return other.row === r && other.col >= index; });
      row.insertBefore(cell, next ? next.cell : null);
    });
    var result = tableGrid(grid.table);
    return (result.slots[item.row][index] || {}).cell || item.cell;
  }

  function removeColumn(grid, item) {
    var index = item.col;
    if (grid.width === 1) { grid.table.remove(); return null; }
    grid.cells.forEach(function (other) {
      if (other.col <= index && other.col + other.colspan > index) {
        if (other.colspan > 1) setSpan(other.cell, 'colspan', other.colspan - 1); else other.cell.remove();
      }
    });
    var result = tableGrid(grid.table), row = result.slots[Math.min(item.row, result.height - 1)];
    return row && (row[Math.min(index, result.width - 1)] || row[0] || {}).cell;
  }

  function neighbour(grid, item, direction) {
    var row = direction === 'down' ? item.row + item.rowspan : item.row;
    var col = direction === 'right' ? item.col + item.colspan : item.col;
    var next = grid.slots[row] && grid.slots[row][col];
    if (!next || next === item || next.group !== item.group || next.row !== row || next.col !== col) return null;
    if (direction === 'right' && next.rowspan === item.rowspan) return next;
    if (direction === 'down' && next.colspan === item.colspan) return next;
    return null;
  }

  function mergeCells(item, other, direction) {
    var cell = item.cell, donor = other.cell;
    if (cell.childNodes.length && donor.childNodes.length) cell.appendChild(document.createElement('br'));
    while (donor.firstChild) cell.appendChild(donor.firstChild);
    if (direction === 'right') setSpan(cell, 'colspan', item.colspan + other.colspan);
    else setSpan(cell, 'rowspan', item.rowspan + other.rowspan);
    donor.remove();
    return cell;
  }

  function splitCell(grid, item) {
    setSpan(item.cell, 'colspan', 1); setSpan(item.cell, 'rowspan', 1);
    for (var r = item.row; r < item.row + item.rowspan; r++) {
      for (var c = item.col; c < item.col + item.colspan; c++) {
        if (r === item.row && c === item.col) continue;
        var cell = blankCell(item.cell);
        if (item.colspan > 1) cell.style.removeProperty('width');
        insertAtColumn(grid.rows[r], cell, c, grid);
      }
    }
    return item.cell;
  }

  window.admTableEditor = function (wrapper, api) {
    var editor = api.editor, selected = null, inserting = false, busy = false, sourceMode = false, selectionDismissed = false;
    var tableButton = wrapper.querySelector('[data-c="table"]');
    var panel = document.createElement('div');
    panel.className = 'wys-table-tools wys-table-panel'; panel.hidden = true;
    panel.setAttribute('role', 'group'); panel.setAttribute('aria-label', 'Редактирование таблицы');
    panel.innerHTML = '<div class="wys-table-heading"><strong>Таблица</strong><button type="button" data-table-action="close" aria-label="Закрыть настройки таблицы">×</button></div>' +
      '<div class="wys-table-insert" hidden><label>Строки <input type="number" data-table-field="rows" value="3" min="1" max="30" step="1"></label><label>Столбцы <input type="number" data-table-field="columns" value="3" min="1" max="20" step="1"></label><button type="button" data-table-action="insert">Создать таблицу</button></div>' +
      '<div class="wys-table-selection" hidden>' +
      '<div class="wys-table-actions" role="group" aria-label="Строки таблицы"><button type="button" data-table-action="row-before">Строка выше</button><button type="button" data-table-action="row-after">Строка ниже</button><button type="button" data-table-action="delete-row">Удалить строку</button></div>' +
      '<div class="wys-table-actions" role="group" aria-label="Столбцы таблицы"><button type="button" data-table-action="column-before">Столбец слева</button><button type="button" data-table-action="column-after">Столбец справа</button><button type="button" data-table-action="delete-column">Удалить столбец</button></div>' +
      '<div class="wys-table-actions" role="group" aria-label="Объединение ячеек"><button type="button" data-table-action="merge-right" title="Объединить с соседней ячейкой справа, сохранив текст">Объединить справа</button><button type="button" data-table-action="merge-down" title="Объединить с соседней ячейкой снизу, сохранив текст">Объединить снизу</button><button type="button" data-table-action="split" title="Текст останется в первой ячейке">Разделить ячейку</button></div>' +
      '<div class="wys-table-dimensions"><label>Ширина ячейки <input type="number" data-table-field="width" min="1" max="2400" step="1" placeholder="Авто"></label><label>Единица ширины <select data-table-field="width-unit"><option value="px">px</option><option value="%">%</option></select></label><label>Высота, px <input type="number" data-table-field="height" min="1" max="2400" step="1" placeholder="Авто"></label><button type="button" data-table-action="apply-size">Применить размеры</button><button type="button" data-table-action="auto-size">Сбросить размеры</button></div>' +
      '<div class="wys-table-colors"><label>Заливка <input type="color" data-table-field="fill" value="#ffffff"></label><label>Код заливки <input type="text" data-table-field="fill-hex" value="#ffffff" maxlength="7" pattern="#[0-9A-Fa-f]{6}" spellcheck="false" autocomplete="off"></label><button type="button" data-table-action="clear-fill">Без заливки</button><label>Цвет текста <input type="color" data-table-field="color" value="#000000"></label><label>Код цвета ячейки <input type="text" data-table-field="color-hex" value="#000000" maxlength="7" pattern="#[0-9A-Fa-f]{6}" spellcheck="false" autocomplete="off"></label></div>' +
      '<div class="wys-table-alignment"><label>Текст по горизонтали <select data-table-field="align"><option value="">По умолчанию</option><option value="left">Слева</option><option value="center">По центру</option><option value="right">Справа</option><option value="justify">По ширине</option></select></label><label>Текст по вертикали <select data-table-field="valign"><option value="">По умолчанию</option><option value="top">Сверху</option><option value="middle">По центру</option><option value="bottom">Снизу</option></select></label></div>' +
      '<div class="wys-table-actions"><button type="button" data-table-action="delete-table">Удалить таблицу</button></div></div>' +
      '<p class="wys-table-hint"></p>';
    editor.before(panel);
    var insertControls = panel.querySelector('.wys-table-insert'), selectionControls = panel.querySelector('.wys-table-selection');
    var hint = panel.querySelector('.wys-table-hint');
    function field(name) { return panel.querySelector('[data-table-field="' + name + '"]'); }
    function blocked() { return busy || sourceMode || api.isSourceMode(); }
    function cleanup(clone) {
      if (clone.removeAttribute) clone.removeAttribute('data-adm-cell-selected');
      clone.querySelectorAll('[data-adm-cell-selected]').forEach(function (cell) { cell.removeAttribute('data-adm-cell-selected'); });
      return clone;
    }
    function clear() {
      cleanup(editor); selected = null; inserting = false; selectionDismissed = true; panel.hidden = true;
      if (tableButton) tableButton.setAttribute('aria-expanded', 'false');
    }
    function cellAt(node) {
      var element = node && (node.nodeType === 1 ? node : node.parentElement);
      var cell = element && element.closest('td,th');
      return cell && editor.contains(cell) && cell.closest('table') ? cell : null;
    }
    function context() {
      if (!selected || !editor.contains(selected)) return null;
      var grid = tableGrid(selected.closest('table'));
      var item = grid.cells.find(function (entry) { return entry.cell === selected; });
      return item ? { grid: grid, item: item } : null;
    }
    function colorValue(value, fallback) {
      if (/^#[a-f\d]{6}$/i.test(value)) return value;
      if (/^rgba\([^)]*,\s*0(?:\.0+)?\s*\)$/i.test(value || '')) return fallback;
      var match = /^rgba?\(\s*(\d+)[, ]+\s*(\d+)[, ]+\s*(\d+)/i.exec(value || '');
      if (!match) return fallback;
      return '#' + match.slice(1, 4).map(function (n) { return Math.min(255, Number(n)).toString(16).padStart(2, '0'); }).join('');
    }
    function disableControls() {
      panel.querySelectorAll('button,input,select').forEach(function (control) { control.disabled = blocked(); });
      var current = context();
      if (!current || blocked()) return;
      ['right', 'down'].forEach(function (direction) {
        panel.querySelector('[data-table-action="merge-' + direction + '"]').disabled = !neighbour(current.grid, current.item, direction);
      });
      panel.querySelector('[data-table-action="split"]').disabled = current.item.rowspan === 1 && current.item.colspan === 1;
    }
    function refresh() {
      if (blocked()) { panel.hidden = true; disableControls(); return; }
      var current = context();
      if (!current && !inserting) { clear(); return; }
      panel.hidden = false; insertControls.hidden = !inserting; selectionControls.hidden = inserting;
      if (tableButton) tableButton.setAttribute('aria-expanded', 'true');
      if (current && !inserting) {
        var cell = current.item.cell, style = window.getComputedStyle(cell);
        var width = /^(\d+(?:\.\d+)?)(px|%)?$/.exec(cell.style.width || cell.getAttribute('width') || '');
        field('width').value = width ? width[1] : '';
        field('width-unit').value = width && width[2] ? width[2] : 'px';
        field('width').max = field('width-unit').value === '%' ? '100' : '2400';
        var height = /^(\d+(?:\.\d+)?)(?:px)?$/.exec(cell.style.height || cell.style.minHeight || cell.getAttribute('height') || '');
        field('height').value = height ? height[1] : '';
        ['fill', 'color'].forEach(function (name) {
          var value = colorValue(name === 'fill' ? style.backgroundColor : style.color, name === 'fill' ? '#ffffff' : '#000000');
          field(name).value = field(name + '-hex').value = value;
          field(name + '-hex').removeAttribute('aria-invalid');
        });
        field('align').value = cell.style.textAlign || cell.getAttribute('align') || '';
        field('valign').value = cell.style.verticalAlign || cell.getAttribute('valign') || '';
        hint.textContent = 'Строка ' + (current.item.row + 1) + ' из ' + current.grid.height + ', столбец ' + (current.item.col + 1) + ' из ' + current.grid.width + '. Размеры и цвет применяются к выбранной ячейке. Удаление можно отменить кнопкой «Отменить».';
      } else hint.textContent = 'Выберите размер новой таблицы. Для изменения существующей нажмите на нужную ячейку.';
      disableControls();
    }
    function select(cell) {
      if (selected && selected !== cell) selected.removeAttribute('data-adm-cell-selected');
      selected = cell; inserting = false; selectionDismissed = false;
      if (selected) selected.setAttribute('data-adm-cell-selected', '');
      refresh();
    }
    function focusCell(cell) {
      if (!cell || !editor.contains(cell)) { clear(); editor.focus(); return; }
      var range = document.createRange(); range.selectNodeContents(cell); range.collapse(true);
      var selection = window.getSelection(); editor.focus(); selection.removeAllRanges(); selection.addRange(range);
      select(cell); api.remember();
    }
    function changed(text) { api.changed(); if (text) api.message(text); }
    function updateCell(change, text) {
      if (blocked() || !context()) return;
      api.beforeAction(); change(selected); changed(text); refresh();
    }
    function setDimensions(names) {
      if (blocked() || !context()) return;
      var values = [], invalid = false;
      field('width').max = field('width-unit').value === '%' ? '100' : '2400';
      names.forEach(function (name) {
        var input = field(name), value = input.value;
        var unit = name === 'width' ? field('width-unit').value : 'px', max = unit === '%' ? 100 : 2400;
        if (value !== '' && (!Number.isFinite(Number(value)) || Number(value) <= 0)) { invalid = true; return; }
        values.push({ name: name, size: value === '' ? '' : String(Math.max(1, Math.min(max, Number(value)))) + unit });
      });
      if (invalid) { api.message('Введите положительный размер ячейки. Пустое поле означает автоматический размер.', true); refresh(); return; }
      var needsChange = values.some(function (entry) {
        return selected.hasAttribute(entry.name) || selected.style[entry.name] !== entry.size || entry.name === 'height' && selected.style.minHeight !== entry.size;
      });
      if (!needsChange) return;
      updateCell(function (cell) {
        values.forEach(function (entry) {
          cell.removeAttribute(entry.name); cell.style[entry.name] = entry.size;
          if (entry.name === 'height') cell.style.minHeight = entry.size;
        });
      });
    }
    function setInherited(cell, property, value, legacy) {
      cell.style[property] = value;
      if (legacy) cell.removeAttribute(legacy);
      cell.querySelectorAll('*').forEach(function (child) {
        if (child.closest('td,th') !== cell) return;
        if (child.style[property]) child.style[property] = '';
        if (legacy) child.removeAttribute(legacy);
      });
    }
    function setCellColor(name, value) {
      if (blocked() || !context()) return;
      var color = value.trim(), hex = field(name + '-hex');
      if (!/^#[a-f\d]{6}$/i.test(color)) {
        hex.setAttribute('aria-invalid', 'true');
        api.message('Введите код цвета из шести цифр или букв после #, например #ffffff.', true);
        return;
      }
      color = color.toLowerCase(); hex.removeAttribute('aria-invalid');
      field(name).value = hex.value = color;
      var property = name === 'fill' ? 'backgroundColor' : 'color', legacy = name === 'fill' ? 'bgcolor' : 'color';
      var overrides = name === 'color' && Array.from(selected.querySelectorAll('*')).some(function (child) {
        return child.closest('td,th') === selected && (child.style.color || child.hasAttribute('color'));
      });
      if (colorValue(selected.style[property], '') === color && !selected.hasAttribute(legacy) && !overrides) return;
      updateCell(function (cell) {
        if (name === 'fill') { cell.style.backgroundColor = color; cell.removeAttribute('bgcolor'); }
        else setInherited(cell, 'color', color, 'color');
      });
    }
    function insertTable() {
      if (blocked()) return;
      var rows = Number(field('rows').value), columns = Number(field('columns').value);
      if (!Number.isInteger(rows) || rows < 1 || rows > 30 || !Number.isInteger(columns) || columns < 1 || columns > 20) {
        api.message('Введите от 1 до 30 строк и от 1 до 20 столбцов.', true); return;
      }
      var table = document.createElement('table'), body = table.createTBody();
      table.style.width = '100%'; table.style.borderCollapse = 'collapse'; table.setAttribute('border', '1');
      for (var r = 0; r < rows; r++) {
        var row = body.insertRow();
        for (var c = 0; c < columns; c++) row.appendChild(blankCell());
      }
      api.restore(); api.beforeAction();
      var selection = window.getSelection(), range = selection.rangeCount ? selection.getRangeAt(0) : null;
      var parentTable = range && cellAt(range.startContainer);
      if (parentTable) {
        // Новая таблица после текущей, а не внутри редактируемой ячейки.
        parentTable.closest('table').after(table);
      } else {
        var marker = 'adm-table-' + Date.now() + '-' + Math.random().toString(36).slice(2);
        table.setAttribute('data-adm-new-table', marker);
        var inserted = typeof document.execCommand === 'function' && document.execCommand('insertHTML', false, table.outerHTML + '<p><br></p>');
        table = editor.querySelector('[data-adm-new-table="' + marker + '"]');
        if (!inserted || !table) {
          if (!table) {
            table = document.createElement('table'); table.style.width = '100%'; table.setAttribute('border', '1');
            var fallbackBody = table.createTBody();
            for (var y = 0; y < rows; y++) { var fallbackRow = fallbackBody.insertRow(); for (var x = 0; x < columns; x++) fallbackRow.appendChild(blankCell()); }
            if (range && editor.contains(range.commonAncestorContainer)) { range.deleteContents(); range.insertNode(table); } else editor.appendChild(table);
          }
        }
        table.removeAttribute('data-adm-new-table');
      }
      focusCell(table.rows[0].cells[0]); changed('Таблица добавлена. Сохраните изменения тура.');
    }
    function perform(action) {
      if (action === 'close') { clear(); editor.focus(); return; }
      if (blocked()) return;
      if (action === 'insert') { insertTable(); return; }
      var current = context(); if (!current) return;
      var grid = current.grid, item = current.item, target = selected, text = '';
      if (action === 'apply-size') { setDimensions(['width', 'height']); return; }
      if (action === 'auto-size') { updateCell(function (cell) { cell.style.width = ''; cell.style.height = ''; cell.style.minHeight = ''; cell.removeAttribute('width'); cell.removeAttribute('height'); }); return; }
      if (action === 'clear-fill') { updateCell(function (cell) { cell.style.backgroundColor = ''; cell.style.background = ''; cell.removeAttribute('bgcolor'); }); return; }
      var direction = action === 'merge-right' ? 'right' : action === 'merge-down' ? 'down' : null;
      var other = direction ? neighbour(grid, item, direction) : null;
      if (direction && !other || action === 'split' && item.colspan === 1 && item.rowspan === 1) return;
      api.beforeAction();
      if (action !== 'delete-table') {
        grid = fillGridGaps(grid);
        item = grid.cells.find(function (entry) { return entry.cell === selected; });
        if (direction) other = neighbour(grid, item, direction);
      }
      if (action === 'row-before' || action === 'row-after') { target = addRow(grid, item, action === 'row-after'); text = 'Строка добавлена.'; }
      else if (action === 'column-before' || action === 'column-after') { target = addColumn(grid, item, action === 'column-after'); text = 'Столбец добавлен.'; }
      else if (action === 'delete-row') { target = removeRow(grid, item); text = 'Строка удалена. Действие можно отменить.'; }
      else if (action === 'delete-column') { target = removeColumn(grid, item); text = 'Столбец удалён. Действие можно отменить.'; }
      else if (action === 'delete-table') { grid.table.remove(); target = null; text = 'Таблица удалена. Действие можно отменить.'; }
      else if (direction) { target = mergeCells(item, other, direction); text = 'Ячейки объединены. Текст обеих ячеек сохранён.'; }
      else if (action === 'split') { target = splitCell(grid, item); text = 'Ячейка разделена. Текст сохранён в первой ячейке.'; }
      else return;
      focusCell(target); changed(text);
    }
    panel.addEventListener('pointerdown', function (event) { api.remember(); if (event.target.closest('button')) event.preventDefault(); });
    panel.addEventListener('click', function (event) { var button = event.target.closest('[data-table-action]'); if (button && !button.disabled) perform(button.getAttribute('data-table-action')); });
    panel.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { event.preventDefault(); clear(); editor.focus(); return; }
      if (event.key !== 'Enter' || !event.target.matches('input,select')) return;
      event.preventDefault();
      var name = event.target.getAttribute('data-table-field');
      if (name === 'width' || name === 'height' || name === 'width-unit') setDimensions(['width', 'height']);
      else if (name === 'fill-hex' || name === 'color-hex') setCellColor(name.replace('-hex', ''), event.target.value);
      else if (name === 'rows' || name === 'columns') insertTable();
    });
    ['width', 'height', 'width-unit'].forEach(function (name) {
      ['change', 'blur'].forEach(function (eventName) { field(name).addEventListener(eventName, function () { setDimensions([name === 'width-unit' ? 'width' : name]); }); });
    });
    ['fill', 'color'].forEach(function (name) {
      field(name).addEventListener('input', function () { setCellColor(name, this.value); });
      ['change', 'blur'].forEach(function (eventName) { field(name + '-hex').addEventListener(eventName, function () { setCellColor(name, this.value); }); });
    });
    field('align').addEventListener('change', function () { var align = this.value; updateCell(function (cell) { setInherited(cell, 'textAlign', align, 'align'); }); });
    field('valign').addEventListener('change', function () { var align = this.value; updateCell(function (cell) { cell.style.verticalAlign = align; cell.removeAttribute('valign'); }); });
    editor.addEventListener('click', function (event) {
      if (blocked()) return;
      if (event.target.closest('img')) { clear(); return; }
      var cell = cellAt(event.target); if (cell) { api.remember(); select(cell); } else clear();
    });
    editor.addEventListener('input', function () { if (selected && !editor.contains(selected)) clear(); });
    editor.addEventListener('pointerdown', function () { selectionDismissed = false; });
    editor.addEventListener('keydown', function (event) { if (event.key === 'Escape' && selected) clear(); else selectionDismissed = false; });
    document.addEventListener('selectionchange', function () {
      if (blocked() || inserting || selectionDismissed || panel.contains(document.activeElement) || editor.querySelector('[data-adm-image-selected]')) return;
      var selection = window.getSelection();
      if (!selection.rangeCount || !editor.contains(selection.anchorNode)) return;
      var cell = cellAt(selection.anchorNode);
      if (cell) { if (cell !== selected) select(cell); } else if (selected) clear();
    });
    return {
      openInsert: function () { if (blocked()) return; api.remember(); clear(); inserting = true; refresh(); field('rows').focus(); field('rows').select(); },
      clear: clear,
      refresh: refresh,
      cleanup: cleanup,
      setBusy: function (on) { busy = !!on; disableControls(); },
      setSourceMode: function (on) { sourceMode = !!on; clear(); disableControls(); }
    };
  };
  // Доступно для проверки сложных импортированных таблиц без панели редактора.
  window.admTableEditor.grid = tableGrid;
})();
