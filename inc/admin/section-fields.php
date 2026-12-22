<?php
/** Поля описания привязаны к ключам; подписи и порядок владелец меняет отдельно. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/subcamps-view.php';
require_once dirname(__DIR__) . '/transfer-fields.php';

function adm_section_order(array $keys, array $fallback = []): array
{
    $keys = at_tour_section_keys($keys, $fallback);
    if (!isset($_POST['section_position'])) return $keys;
    if (!is_array($_POST['section_position'])) throw new InvalidArgumentException('Укажите порядок разделов числами от 0 до 9999.');
    $rank = [];
    foreach ($keys as $i => $key) {
        $value = $_POST['section_position'][$key] ?? (string) (($i + 1) * 10);
        if (!is_scalar($value) || !preg_match('~^\d{1,4}$~D', (string) $value)) throw new InvalidArgumentException('Укажите порядок разделов числами от 0 до 9999.');
        $rank[$key] = [(int) $value, $i];
    }
    usort($keys, static fn(string $a, string $b): int => $rank[$a] <=> $rank[$b]);
    return $keys;
}

function adm_section_order_write(int $id, array $keys): void
{
    db()->prepare('DELETE FROM atour_settings WHERE k=?')->execute(['tour.sectionOrder.' . $id]);
    db()->prepare('INSERT INTO atour_settings(k,v) VALUES(?,?)')->execute(['tour.sectionOrder.' . $id,
        json_encode(array_values($keys), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
}

function adm_section_header(string $key, string $title, int $position, string $hint = ''): string
{
    return '<div class="section-editor-head"><label>Название раздела на сайте<input type="text" name="section_title[' . adm_e($key) . ']" value="' . adm_e($title)
        . '" maxlength="190" aria-label="Название раздела на сайте"></label><label class="section-editor-position">Порядок<input type="number" name="section_position[' . adm_e($key) . ']" value="'
        . $position . '" min="0" max="9999" step="1" aria-label="Порядок раздела"></label>'
        . ($hint !== '' ? '<p class="hint">' . adm_e($hint) . '</p>' : '') . '</div>';
}

/** The source hash prevents an open editor from replacing another colleague's transfer edits. */
function adm_transfer_fields_editor(string $key, string $html): string
{
    $fields = at_transfer_fields_decode($html);
    $prefix = 'transfer_fields[' . $key . ']';
    $out = '<div class="transfer-fields-editor"><input type="hidden" name="transfer_fields_present[' . adm_e($key) . ']" value="1">'
        . '<input type="hidden" name="transfer_original_hash[' . adm_e($key) . ']" value="' . hash('sha256', $html) . '">'
        . '<input type="hidden" name="section[' . adm_e($key) . ']" value="' . adm_e($html) . '">'
        . '<p class="muted small">Заполните поля отдельно — на сайте они останутся оформленной карточкой. Каждый пункт включённых услуг вводите с новой строки.</p><div class="grid2">'
        . adm_input($prefix . '[title]', $fields['title'], 'Заголовок трансфера', ['maxlength' => 300, 'placeholder' => 'Групповой ж/д трансфер'])
        . adm_input($prefix . '[price]', $fields['price'], 'Цена трансфера', ['maxlength' => 500, 'placeholder' => '25 900 ₽'], 'Можно указать условия оплаты и примечание к цене.')
        . '<div style="grid-column:1/-1">' . adm_input($prefix . '[route]', $fields['route'], 'Направление', ['maxlength' => 1000, 'placeholder' => 'Москва — Туапсе — Москва']) . '</div>'
        . '<div style="grid-column:1/-1">' . adm_textarea($prefix . '[included]', $fields['included'], 'В стоимость входит', ['rows' => 7, 'maxlength' => 20000]) . '</div></div>'
        . '<details class="transfer-extra-editor"' . (trim($fields['extra_html']) !== '' ? ' open' : '') . '><summary>Дополнительный текст, ссылки и фотографии</summary>'
        . '<p class="muted small">Здесь сохранены материалы, которые не относятся однозначно к четырём полям выше. Удаляйте их только при необходимости.</p>'
        . adm_html($prefix . '[extra_html]', $fields['extra_html'], '', 5) . '</details></div>';
    return $out;
}

function adm_transfer_fields_post(string $key, string $currentHtml, array &$errors): string
{
    if (($_POST['transfer_fields_present'][$key] ?? '') !== '1') {
        return at_sanitize_html(is_scalar($_POST['section'][$key] ?? '') ? (string) ($_POST['section'][$key] ?? '') : '');
    }
    $hash = $_POST['transfer_original_hash'][$key] ?? '';
    if (!is_string($hash) || !hash_equals(hash('sha256', $currentHtml), $hash)) {
        $errors[] = 'Трансфер уже изменён в другой вкладке. Обновите страницу перед сохранением.';
        return $currentHtml;
    }
    $row = $_POST['transfer_fields'][$key] ?? null;
    if (!is_array($row)) { $errors[] = 'Поля трансфера получены не полностью. Обновите страницу.'; return $currentHtml; }
    $decoded = at_transfer_fields_decode($currentHtml);
    $values = [];
    foreach (['title' => 300, 'price' => 500, 'route' => 1000, 'included' => 20000, 'extra_html' => 1000000] as $field => $limit) {
        if (!is_string($row[$field] ?? null) || mb_strlen($row[$field]) > $limit) {
            $errors[] = 'Проверьте полноту и длину полей трансфера.';
            return $currentHtml;
        }
        $values[$field] = $field === 'extra_html' ? at_sanitize_html($row[$field]) : trim($row[$field]);
    }
    // Browser normalization of the rich remainder is not an intentional edit.
    if (at_sanitize_html($decoded['extra_html']) === $values['extra_html']) $values['extra_html'] = $decoded['extra_html'];
    return at_transfer_fields_html(array_replace($decoded, $values));
}
