<?php
/** Лагеря внутри комплекса редактируются только со страницы родительского тура. */
declare(strict_types=1);
require_once __DIR__ . '/section-fields.php';
require_once __DIR__ . '/tour-payload.php';

const ADM_SUBCAMP_SECTIONS = ['description' => 'Описание', 'residence' => 'Размещение', 'infrastructure' => 'Инфраструктура', 'programm' => 'Программа'];

function adm_subcamp_list(array $tour): string
{
    if (!function_exists('at_subcamps_list')) return '';
    $id = (int) $tour['id'];
    $children = at_subcamps_list($id, false);
    $h = '<section class="card subcamps" id="tour-subcamps"><div class="row"><h2>Лагеря комплекса</h2>'
        . '<a class="btn g sm right" href="' . adm_url('tours', ['id' => $id, 'subcamp' => 'new']) . '">+ Добавить лагерь комплекса</a></div>'
        . '<p class="muted small">У каждого лагеря — свои фотографии, описание и смены. Они открываются внутри этого тура и не создают отдельные карточки в каталоге.</p>';
    if (!$children) return $h . '<p class="muted">Лагеря комплекса ещё не добавлены.</p></section>';
    $h .= '<div class="subcamp-list">';
    foreach ($children as $child) {
        $data = (array) ($child['data'] ?? []);
        $h .= '<a class="subcamp-row" href="' . adm_url('tours', ['id' => $id, 'subcamp' => (int) $child['id']]) . '">'
            . '<img src="' . adm_e(at_img_src((string) ($data['cover'] ?? ''))) . '" alt="" loading="lazy"><span><strong>' . adm_e($child['title']) . '</strong>'
            . '<small>' . count((array) ($data['shift_ids'] ?? [])) . ' ' . at_plural(count((array) ($data['shift_ids'] ?? [])), ['смена', 'смены', 'смен']) . ' · /' . adm_e($child['slug']) . '/</small></span>'
            . '<span class="chip ' . (!empty($child['is_active']) ? 'on' : '') . '">' . (!empty($child['is_active']) ? 'Показывается' : 'Скрыт') . '</span><span aria-hidden="true">→</span></a>';
    }
    return $h . '</div></section>';
}

/** @return array{0:int,1:array<int,string>,2:array<string,mixed>} */
function adm_subcamp_save(int $parentId, int $childId): array
{
    $parent = at_tour_by_id($parentId);
    $old = $childId > 0 ? at_subcamp_by_id($parentId, $childId) : null;
    if ($parent === null || ($childId > 0 && $old === null)) {
        return [0, ['Лагерь комплекса не найден или относится к другому туру.'], ['id' => $childId, 'title' => '', 'slug' => '', 'is_active' => 0, 'sort_order' => 0, 'data' => []]];
    }
    if (($error = adm_tour_payload_check(true)) !== null) {
        return [0, [$error], $old ?? ['id' => 0, 'title' => '', 'slug' => '', 'is_active' => 1, 'sort_order' => 0, 'data' => []]];
    }
    $errors = [];
    $text = static fn(mixed $value, int $limit): string => mb_substr(trim(is_scalar($value) ? (string) $value : ''), 0, $limit);
    $row = ['title' => $text($_POST['title'] ?? '', 300), 'slug' => at_slugify($text($_POST['slug'] ?? '', 190) ?: $text($_POST['title'] ?? '', 300)),
        'is_active' => !empty($_POST['is_active']) ? 1 : 0, 'sort_order' => (int) ($_POST['sort_order'] ?? 0)];
    if (mb_strlen($row['title']) < 3) $errors[] = 'Укажите название лагеря.';
    if ($row['slug'] === '') $errors[] = 'Укажите URL (slug) лагеря.';
    foreach (at_subcamps_list($parentId, false) as $other) {
        if ((int) $other['id'] !== $childId && $other['slug'] === $row['slug']) {
            $errors[] = 'Такой URL (slug) уже занят другим лагерем этого комплекса.';
            break;
        }
    }
    $media = static function (mixed $value) use ($text, &$errors): string {
        $url = $text($value, 500);
        if ($url !== '' && !preg_match('~^(?:/(?!/)|https?://)[^\s<>]+$~iD', $url)) {
            $errors[] = 'Адрес фотографии должен начинаться с / или https://.';
            return '';
        }
        return $url;
    };
    $data = ['short' => $text($_POST['short'] ?? '', 1000), 'address' => $text($_POST['address'] ?? '', 300), 'age_text' => $text($_POST['age_text'] ?? '', 120),
        'season_text' => $text($_POST['season_text'] ?? '', 120), 'seasons' => array_values(array_intersect(adm_list('seasons'), array_keys(ATOUR_SEASONS))),
        'cover' => $media($_POST['cover'] ?? ''), 'images' => [], 'sections' => [], 'shift_ids' => (array) ($old['data']['shift_ids'] ?? [])];
    $mapInput = trim(is_scalar($_POST['map_url'] ?? '') ? (string) ($_POST['map_url'] ?? $old['data']['map_url'] ?? '') : '');
    $data['map_url'] = at_tour_map_url_normalize($mapInput);
    if ($mapInput !== '' && $data['map_url'] === '') {
        $errors[] = 'Укажите ссылку https://yandex.ru/maps/ на точку в Яндекс Картах.';
        $data['map_url'] = $mapInput;
    }
    foreach ((array) ($_POST['images'] ?? []) as $image) {
        if (!is_array($image)) continue;
        $url = $media($image['url'] ?? '');
        if ($url !== '') $data['images'][] = ['url' => $url, 'alt' => $text($image['alt'] ?? '', 300)];
    }
    if ($data['cover'] === '' && $data['images']) $data['cover'] = $data['images'][0]['url'];
    try { $data['section_order'] = adm_section_order(array_keys(ADM_SUBCAMP_SECTIONS), (array) ($old['data']['section_order'] ?? [])); }
    catch (InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
    foreach (ADM_SUBCAMP_SECTIONS as $key => $title) {
        $html = at_sanitize_html(is_scalar($_POST['section'][$key] ?? '') ? (string) ($_POST['section'][$key] ?? '') : '');
        $data['sections'][] = ['skey' => $key, 'title' => $text($_POST['section_title'][$key] ?? '', 190) ?: $title, 'html' => $html];
    }
    $shifts = [];
    $year = at_tour_year($data['season_text'], $row['title']);
    if ($year === null) $year = at_tour_year($parent['season_text'] ?? '', (string) $parent['title']);
    $date = static fn(string $v): ?string => preg_match('~^\d{4}-\d{2}-\d{2}$~D', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    foreach ((array) ($_POST['shifts'] ?? []) as $shift) {
        if (!is_array($shift) || $text($shift['name'] ?? '', 300) === '') continue;
        $start = $date($text($shift['start'] ?? '', 10)); $end = $date($text($shift['end'] ?? '', 10));
        if ($start === null) [$start, $end] = at_shift_parse_dates($text($shift['name'], 300), $year);
        if ($start !== null && $end !== null && $end < $start) $errors[] = 'Дата выезда не может быть раньше даты заезда.';
        $price = $text($shift['price'] ?? '', 16); $seats = $text($shift['seats_left'] ?? '', 16);
        $availability = $text($shift['availability'] ?? '', 20);
        $shifts[] = ['id' => max(0, (int) ($shift['id'] ?? 0)), 'group_name' => $row['title'], 'name' => $text($shift['name'], 300),
            'start_date' => $start, 'end_date' => $end ?? $start, 'price' => ctype_digit($price) ? (int) $price : null,
            'price_text' => $text($shift['price_text'] ?? '', 120) ?: null, 'availability' => isset(ADM_AVAIL[$availability]) ? $availability : 'AVAILABLE',
            'seats_left' => ctype_digit($seats) ? (int) $seats : null];
    }
    $draft = $row + ['id' => $childId, 'tour_id' => $parentId, 'data' => $data, '_shifts' => $shifts];
    if ($errors) return [0, array_values(array_unique($errors)), $draft];
    try {
        return [at_subcamp_save($parentId, $childId, $row, $data, $shifts), [], $draft];
    } catch (Throwable $error) {
        return [0, ['Не удалось сохранить: ' . $error->getMessage()], $draft];
    }
}

function adm_subcamp_request(int $parentId): string
{
    $parent = at_tour_by_id($parentId);
    if ($parent === null) return '<div class="alert err">Родительский тур не найден.</div>';
    [$childId, $errors, $draft] = adm_subcamp_save($parentId, (int) ($_POST['subcamp_id'] ?? 0));
    if (!$errors) adm_redirect('tours', ['id' => $parentId, 'subcamp' => $childId, 'ok' => 1, 'msg' => 'Лагерь комплекса сохранён.']);
    return adm_subcamp_form($parent, $draft, $errors);
}

function adm_subcamp_form(array $parent, array $child, array $errors): string
{
    $parentId = (int) $parent['id']; $id = (int) $child['id'];
    $data = (array) ($child['data'] ?? []);
    $tour = at_subcamp_tour($parent, $child);
    $shifts = $child['_shifts'] ?? $tour['shifts'] ?? [];
    $shifts = array_map(static fn(array $s): array => ['id' => $s['id'] ?? 0, 'group' => $s['group_name'] ?? $child['title'], 'name' => $s['name'] ?? '',
        'start' => $s['start_date'] ?? '', 'end' => $s['end_date'] ?? '', 'price' => $s['price'] ?? '', 'price_text' => $s['price_text'] ?? '',
        'availability' => $s['availability'] ?? 'AVAILABLE', 'seats_left' => $s['seats_left'] ?? ''], $shifts);
    $sections = array_column((array) ($data['sections'] ?? []), null, 'skey');
    $h = '<div class="row subcamp-breadcrumb"><a class="btn g sm" href="' . adm_url('tours', ['id' => $parentId]) . '#tour-subcamps">← ' . adm_e($parent['title']) . '</a>'
        . '<span class="muted">Лагерь комплекса</span></div>';
    if ($errors) $h .= '<div class="alert err">' . implode('<br>', array_map('adm_e', $errors)) . '</div>';
    $h .= '<form method="post" data-tour-editor data-ui="basic"><input type="hidden" name="csrf" value="' . adm_e(adm_csrf()) . '"><input type="hidden" name="action" value="save-subcamp">'
        . '<input type="hidden" name="id" value="' . $parentId . '"><input type="hidden" name="subcamp_id" value="' . $id . '"><input type="hidden" name="ui" value="basic">' . adm_tour_collection_inputs(true)
        . '<div class="savebar"><div style="min-width:0;flex:1"><div class="t" data-ed-title>' . adm_e($child['title'] ?: 'Новый лагерь комплекса') . '</div><div class="w" data-ed-warn></div></div><button class="btn">Сохранить лагерь</button></div>'
        . '<div class="tabs" role="tablist">';
    foreach (['basic' => 'Основное', 'shifts' => 'Смены и цены', 'photos' => 'Фото', 'content' => 'Описание'] as $key => $label) {
        $h .= '<button type="button" role="tab" data-tab="' . $key . '">' . $label . '</button>';
    }
    $h .= '</div><section class="card tabp" data-tabp="basic"><div class="grid2"><div style="grid-column:1/-1">'
        . adm_input('title', $child['title'] ?? '', 'Название лагеря', ['required' => true, 'maxlength' => 300]) . '</div>'
        . adm_input('slug', $child['slug'] ?? '', 'URL (slug)', ['maxlength' => 190], 'уникальный внутри комплекса; пусто — из названия')
        . adm_input('sort_order', $child['sort_order'] ?? 0, 'Порядок внутри комплекса', ['type' => 'number'])
        . '<div style="grid-column:1/-1">' . adm_checkbox('is_active', !empty($child['is_active']), 'Показывать лагерь на странице комплекса')
        . '<p class="muted small">Лагерь виден посетителям, когда родительский тур опубликован.</p>'
        . adm_textarea('short', $data['short'] ?? '', 'Краткое описание', ['rows' => 3, 'maxlength' => 1000]) . '</div>'
        . adm_input('address', $data['address'] ?? '', 'Адрес / место', ['maxlength' => 300]) . adm_input('age_text', $data['age_text'] ?? '', 'Возраст', ['maxlength' => 120])
        . '<div style="grid-column:1/-1">' . adm_input('map_url', $data['map_url'] ?? '', 'Ссылка на точную точку в Яндекс Картах', ['type' => 'url', 'maxlength' => 2048, 'placeholder' => 'https://yandex.ru/maps/'], 'Откройте нужную точку в Яндекс Картах → «Поделиться» → «Скопировать ссылку». Оставьте поле пустым, чтобы использовать точку родительского комплекса.') . '</div>'
        . adm_input('season_text', $data['season_text'] ?? '', 'Сезон подписью', ['maxlength' => 120]) . '<div><label>Сезоны</label>';
    $seasons = is_array($data['seasons'] ?? null) ? $data['seasons'] : at_split((string) ($data['seasons'] ?? ''));
    foreach (ATOUR_SEASONS as $key => $label) $h .= adm_checkbox('seasons[]', in_array($key, $seasons, true), $label, $key);
    $h .= '</div></div></section><section class="card tabp" data-tabp="shifts"><p class="muted small">Смены этого лагеря. Группа при сохранении получает название лагеря; смены остальных лагерей остаются без изменений.</p>'
        . adm_subcamp_shift_editor($shifts, (string) ($child['title'] ?? '')) . '</section>';
    $h .= '<section class="card tabp" data-tabp="photos">' . adm_subcamp_gallery((array) ($data['images'] ?? []), (string) ($data['cover'] ?? '')) . '</section>'
        . '<section class="card tabp" data-tabp="content"><p class="muted small">Пустые разделы на сайте не показываются. Названия можно менять; меньшее число в поле «Порядок» поднимает раздел выше.</p>';
    $position = 0;
    foreach (at_tour_section_keys(array_keys(ADM_SUBCAMP_SECTIONS), (array) ($data['section_order'] ?? [])) as $key) {
        $position += 10;
        $h .= '<div class="tour-section-editor" data-section="' . $key . '">'
            . adm_section_header($key, (string) ($sections[$key]['title'] ?? ADM_SUBCAMP_SECTIONS[$key]), $position)
            . adm_html('section[' . $key . ']', $sections[$key]['html'] ?? '', '', 8) . '</div>';
    }
    return $h . '</section><div class="row"><button class="btn">Сохранить лагерь</button><a class="btn g" href="' . adm_url('tours', ['id' => $parentId]) . '#tour-subcamps">К комплексу</a></div><input type="hidden" name="tour_complete" value="1"></form>';
}

/** Использует те же строки смен и JS редактора, что и родительский тур. */
function adm_subcamp_shift_editor(array $shifts, string $title): string
{
    $h = '<div data-shifts data-next="' . count($shifts) . '"><div style="overflow-x:auto"><table class="shifts"><thead><tr><th>Лагерь</th><th>Название</th><th>Заезд</th><th>Выезд</th><th>Дней</th><th>Цена, ₽</th><th>Текст цены</th><th>Места</th><th></th></tr></thead><tbody class="rep-list">';
    foreach ($shifts as $i => $shift) $h .= adm_shift_row((string) $i, $shift);
    $h .= '</tbody></table></div><template>' . adm_shift_row('__i__', ['group' => $title]) . '</template><datalist id="shift-groups"><option value="' . adm_e($title) . '"></datalist>'
        . '<div class="row" style="margin-top:10px"><button type="button" class="btn g sm" data-add>+ Добавить смену</button><button type="button" class="btn g sm" data-next-season>Перенести на следующий сезон</button>'
        . '<label>Все цены на <input type="number" data-percent placeholder="+10" style="width:5rem"> %</label><button type="button" class="btn g sm" data-apply-percent>Применить</button></div>'
        . '<details class="gen"><summary>Сгенерировать смены подряд</summary><div class="grid6"><label>Первый заезд<input type="date" data-gen="start"></label><label>Дней в смене<input type="number" data-gen="days" value="21" min="1"></label>'
        . '<label>Количество смен<input type="number" data-gen="count" value="4" min="1" max="20"></label><label>Перерыв, дней<input type="number" data-gen="gap" value="0" min="0"></label>'
        . '<label>Цена, ₽<input type="number" data-gen="price"></label><label>Лагерь<input type="text" data-gen="group" value="' . adm_e($title) . '"></label></div><button type="button" class="btn sm" data-generate>Создать смены</button></details></div>';
    return $h;
}

function adm_subcamp_gallery(array $images, string $cover): string
{
    $item = static function (string $i, string $url, string $alt) use ($cover): string {
        return '<figure class="gal-item" data-url="' . adm_e($url) . '"><img src="' . adm_e($url !== '' ? at_img_src($url) : '') . '" alt="" loading="lazy"><span class="gal-cover"' . ($url !== '' && $url === $cover ? '' : ' hidden') . '>ОБЛОЖКА</span>'
            . '<input type="hidden" name="images[' . $i . '][url]" value="' . adm_e($url) . '"><div class="gal-ctl"><button data-left title="Левее">←</button><button data-right title="Правее">→</button>'
            . '<button data-cover title="Сделать обложкой">★</button><button data-del class="x" title="Удалить">✕</button></div><input type="text" name="images[' . $i . '][alt]" value="' . adm_e($alt) . '" placeholder="Подпись (alt)"></figure>';
    };
    $h = '<div data-gallery-ed data-next="' . count($images) . '"><label class="dropzone"><input type="file" accept="image/*" multiple hidden><span data-dz-text data-idle="Перетащите фотографии сюда или нажмите, чтобы выбрать">Перетащите фотографии сюда или нажмите, чтобы выбрать</span><small>JPG, PNG, WebP до 8 МБ каждая</small></label><div class="gal-grid rep-list">';
    foreach ($images as $i => $image) $h .= $item((string) $i, (string) ($image['url'] ?? ''), (string) ($image['alt'] ?? ''));
    return $h . '</div><template>' . $item('__i__', '__url__', '') . '</template></div><label>Обложка</label><div class="img-field"><img src="' . adm_e(at_img_src($cover)) . '" alt="" data-cover-preview>'
        . '<input type="text" name="cover" value="' . adm_e($cover) . '" data-cover-input placeholder="/media.php?id=N или https://"></div>';
}
