<?php
/** Programme-card form fields. Display mode never removes the ordinary rich-text fields. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/programme-days.php';

function adm_programme_days_photo(string $field, string $value, string $label, int|string $index = '__day__'): string
{
    try { $preview = at_programme_image_url($value); if ($preview !== '') $preview = at_img_src($preview); }
    catch (InvalidArgumentException $error) { $preview = ''; }
    return '<div class="programme-day-photo" data-programme-photo data-programme-source-url="' . adm_e($value) . '" data-programme-preview-url="' . adm_e($preview) . '">'
        . '<label><span>' . adm_e($label) . '</span><input type="text" inputmode="url" name="' . adm_e('programme_days[days][' . $index . '][' . $field . ']')
        . '" data-programme-field="' . adm_e($field) . '" data-programme-photo-url value="' . adm_e($value) . '" maxlength="2048" placeholder="Загрузите фото или вставьте ссылку"></label>'
        . '<div class="programme-day-photo__preview"><img data-programme-photo-preview alt="" decoding="async"'
        . ($preview !== '' ? ' src="' . adm_e($preview) . '"' : ' hidden') . '><span data-programme-photo-empty' . ($preview !== '' ? ' hidden' : '') . '>Изображение не выбрано</span></div>'
        . '<div class="programme-day-photo__actions"><label class="programme-day-upload"><span>Загрузить фото</span><input type="file" accept="image/*" data-programme-upload aria-label="' . adm_e('Загрузить: ' . $label) . '"></label>'
        . '<button type="button" class="btn g sm" data-programme-action="photo-clear">Убрать фото</button></div></div>';
}

/** Image fields are flattened because the form decoder accepts at most three bracket levels. */
function adm_programme_days_row(array $day, int|string $index): string
{
    $string = static fn(mixed $value): string => is_scalar($value) ? (string) $value : '';
    $images = is_array($day['images'] ?? null) ? array_values($day['images']) : [$day['image1'] ?? '', $day['image2'] ?? '', $day['image3'] ?? ''];
    $number = is_int($index) ? (string) ($index + 1) : '1';
    $out = '<article class="programme-day-editor" data-programme-day aria-label="День ' . $number . '"><header class="programme-day-editor__head"><h3 data-programme-day-number>День ' . $number . '</h3>'
        . '<div class="programme-day-editor__actions"><button type="button" class="btn g sm" data-programme-action="up" aria-label="Поднять день">↑ Выше</button>'
        . '<button type="button" class="btn g sm" data-programme-action="down" aria-label="Опустить день">↓ Ниже</button>'
        . '<button type="button" class="btn g sm programme-day-remove" data-programme-action="remove">Удалить день</button></div></header>'
        . '<label>Название дня<input type="text" name="' . adm_e('programme_days[days][' . $index . '][title]') . '" data-programme-field="title" value="' . adm_e($string($day['title'] ?? '')) . '" maxlength="160" placeholder="Например: Знакомство с Пекином"></label>'
        . '<label>Краткий план<textarea name="' . adm_e('programme_days[days][' . $index . '][summary]') . '" data-programme-field="summary" rows="4" maxlength="2000" placeholder="Один пункт плана — одна строка">' . adm_e($string($day['summary'] ?? '')) . '</textarea></label>'
        . '<div class="programme-day-photos">' . adm_programme_days_photo('cover', $string($day['cover'] ?? ''), 'Фон карточки', $index)
        . adm_programme_days_photo('image1', $string($images[0] ?? ''), 'Подробнее: фото 1', $index)
        . adm_programme_days_photo('image2', $string($images[1] ?? ''), 'Подробнее: фото 2 (необязательно)', $index)
        . adm_programme_days_photo('image3', $string($images[2] ?? ''), 'Подробнее: фото 3 (необязательно)', $index) . '</div></article>';
    return $out;
}

/** Root integration wraps this and [data-programme-days-normal] in [data-programme-days-scope]. */
function adm_programme_days_editor(array $config): string
{
    $enabled = in_array($config['enabled'] ?? false, [true, 1, '1'], true);
    $days = is_array($config['days'] ?? null) ? array_values($config['days']) : [];
    $out = '<div class="programme-days-editor" data-programme-days-editor><input type="hidden" name="programme_days_present" value="1"><input type="hidden" name="programme_days[days]" value="">'
        . '<fieldset class="programme-days-mode"><legend>Как показывать программу</legend>'
        . '<label><input type="radio" name="programme_days[enabled]" value="0"' . (!$enabled ? ' checked' : '') . '> Обычное описание</label>'
        . '<label><input type="radio" name="programme_days[enabled]" value="1"' . ($enabled ? ' checked' : '') . '> Карточки по дням</label></fieldset>'
        . '<p class="programme-days-mode-hint">Оба варианта сохраняются. На сайте показывается выбранный формат.</p>'
        . '<div data-programme-days-cards' . (!$enabled ? ' hidden' : '') . '><p class="programme-days-help">Добавьте до 30 дней. В кратком плане вводите каждый пункт с новой строки. Для каждого дня загрузите от одного до трёх подробных изображений. Если фон не выбран, карточка использует первое фото.</p>'
        . '<div class="programme-days-list" data-programme-days-list>';
    foreach ($days as $index => $day) $out .= adm_programme_days_row(is_array($day) ? $day : [], $index);
    $out .= '</div><p class="programme-days-empty" data-programme-days-empty' . ($days ? ' hidden' : '') . '>Дни ещё не добавлены.</p>'
        . '<div class="programme-days-footer"><button type="button" class="btn" data-programme-action="add">+ Добавить день</button>'
        . '<span data-programme-days-count>' . count($days) . ' / 30</span>'
        . '<button type="button" class="btn g" data-programme-action="undo" hidden>Отменить удаление</button></div>'
        . '<template data-programme-days-template>' . adm_programme_days_row([], '__day__') . '</template></div>'
        . '<p class="programme-days-status" data-programme-days-status role="status" aria-live="polite" hidden></p></div>';
    return $out;
}
