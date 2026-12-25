<?php
/** Complete editor snapshots only: a partial POST must never replace saved collections. */
declare(strict_types=1);

const ADM_TOUR_PAYLOAD_MAX_BYTES = 8 * 1024 * 1024;

/** Empty repeaters need an explicit value in a native form as well as in JSON. */
function adm_tour_collection_inputs(bool $child = false): string
{
    $names = $child ? ['shifts', 'images', 'section', 'section_title', 'seasons']
        : ['shifts', 'images', 'documents', 'section', 'section_title', 'seasons', 'tags'];
    return implode('', array_map(static fn(string $name): string => '<input type="hidden" name="' . $name . '" value="">', $names));
}

/** Decode ordered FormData pairs without parse_str's max_input_vars truncation. */
function adm_tour_payload_decode(array $post): array
{
    if (!array_key_exists('tour_payload', $post)) return $post;
    $raw = $post['tour_payload'];
    if (!is_string($raw) || strlen($raw) > ADM_TOUR_PAYLOAD_MAX_BYTES) {
        throw new InvalidArgumentException('Форма слишком большая. Сохранённые данные не изменены.');
    }
    try { $pairs = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { throw new InvalidArgumentException('Форма получена не полностью. Сохранённые данные не изменены.', 0, $error); }
    if (!is_array($pairs) || !array_is_list($pairs) || count($pairs) > 50000) {
        throw new InvalidArgumentException('Не удалось прочитать форму. Сохранённые данные не изменены.');
    }
    $decoded = [];
    foreach ($pairs as $pair) {
        if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2 || !is_string($pair[0]) || !is_string($pair[1])
            || !preg_match('~^[a-z][a-z0-9_]*(?:\[[a-zA-Z0-9_]*\]){0,3}$~D', $pair[0]) || strlen($pair[0]) > 200) {
            throw new InvalidArgumentException('Некорректные поля формы. Сохранённые данные не изменены.');
        }
        preg_match_all('~^[a-z][a-z0-9_]*|\[([a-zA-Z0-9_]*)\]~', $pair[0], $matches, PREG_SET_ORDER);
        $target =& $decoded;
        foreach ($matches as $i => $match) {
            $key = $i === 0 ? $match[0] : $match[1];
            if ($key === '') $key = $target === [] ? 0 : max(array_merge([-1], array_filter(array_keys($target), 'is_int'))) + 1;
            if ($i === count($matches) - 1) { $target[$key] = $pair[1]; break; }
            if (!isset($target[$key]) || !is_array($target[$key])) $target[$key] = [];
            $target =& $target[$key];
        }
        unset($target);
    }
    // The normal admin CSRF check has already checked the outer fields. Never replace its identity.
    foreach (['csrf', 'action', 'id', 'subcamp_id', 'ui', 'tour_complete'] as $key) {
        if (array_key_exists($key, $post) !== array_key_exists($key, $decoded)
            || (array_key_exists($key, $post) && (!is_string($post[$key]) || $post[$key] !== $decoded[$key]))) {
            throw new InvalidArgumentException('Форма получена не полностью. Сохранённые данные не изменены.');
        }
    }
    return $decoded;
}

/** Validate before even starting the save transaction; explicit empty lists remain valid. */
function adm_tour_payload_check(bool $child = false): ?string
{
    try {
        $post = adm_tour_payload_decode($_POST);
        if (($post['tour_complete'] ?? null) !== '1' || ($post['action'] ?? null) !== ($child ? 'save-subcamp' : 'save')) {
            throw new InvalidArgumentException('Форма получена не полностью. Обновите страницу перед сохранением. Сохранённые данные не изменены.');
        }
        if (!$child && !in_array($post['status'] ?? null, ['draft', 'published', 'archived'], true)) {
            throw new InvalidArgumentException('Не получен статус публикации. Сохранённые данные не изменены.');
        }
        $required = $child ? ['title', 'slug', 'short', 'address', 'age_text', 'season_text', 'cover', 'sort_order']
            : ['title', 'slug', 'type', 'region_id', 'short', 'address', 'age_text', 'age_min', 'age_max', 'website',
                'price_text', 'price_min', 'price_note', 'cover', 'banner', 'season_text', 'internal_note', 'sort_order',
                'seo_title', 'meta_description', 'meta_keywords'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $post) || !is_scalar($post[$key])) throw new InvalidArgumentException('Форма получена не полностью. Сохранённые данные не изменены.');
        }
        foreach ($child ? ['id', 'subcamp_id'] : ['id'] as $key) {
            if (!isset($post[$key]) || !is_scalar($post[$key]) || !ctype_digit((string) $post[$key])) {
                throw new InvalidArgumentException('Не получен номер записи. Сохранённые данные не изменены.');
            }
        }
        foreach ($post as $key => $value) {
            if (!in_array($key, ['shifts', 'images', 'documents', 'section', 'section_title', 'section_position', 'seasons', 'tags', 'transfer_fields', 'transfer_fields_present', 'transfer_original_hash', 'programme_days'], true)
                && !is_scalar($value)) throw new InvalidArgumentException('Некорректные поля формы. Сохранённые данные не изменены.');
        }
        $collections = $child ? ['shifts', 'images', 'section', 'section_title', 'seasons']
            : ['shifts', 'images', 'documents', 'section', 'section_title', 'seasons', 'tags'];
        foreach ($collections as $key) {
            if (!array_key_exists($key, $post)) throw new InvalidArgumentException('Форма получена не полностью. Сохранённые данные не изменены.');
            if ($post[$key] === '') $post[$key] = [];
            if (!is_array($post[$key])) throw new InvalidArgumentException('Некорректный список в форме. Сохранённые данные не изменены.');
        }
        foreach (['section', 'section_title', 'section_position', 'seasons', 'tags', 'transfer_fields_present', 'transfer_original_hash'] as $key) {
            if (!array_key_exists($key, $post)) continue;
            if (!is_array($post[$key]) || count($post[$key]) > 2000) throw new InvalidArgumentException('Некорректный список в форме. Сохранённые данные не изменены.');
            foreach ($post[$key] as $value) if (!is_scalar($value)) throw new InvalidArgumentException('Некорректное значение в форме. Сохранённые данные не изменены.');
        }
        foreach (['shifts' => ['id', 'group', 'name', 'start', 'end', 'price', 'price_text', 'availability', 'seats_left'], 'images' => ['url', 'alt'], 'documents' => ['label', 'url']] as $key => $fields) {
            if ($child && $key === 'documents') continue;
            if (count($post[$key]) > 2000) throw new InvalidArgumentException('Слишком много строк в форме. Сохранённые данные не изменены.');
            foreach ($post[$key] as $row) {
                if (!is_array($row)) throw new InvalidArgumentException('Некорректная строка в форме. Сохранённые данные не изменены.');
                foreach ($fields as $field) if (!array_key_exists($field, $row) || !is_scalar($row[$field])) {
                    throw new InvalidArgumentException('Строка формы получена не полностью. Сохранённые данные не изменены.');
                }
                foreach ($row as $value) if (!is_scalar($value)) throw new InvalidArgumentException('Некорректная строка в форме. Сохранённые данные не изменены.');
            }
        }
        if (isset($post['programme_days_present'])) {
            $days = $post['programme_days'] ?? null;
            if ($post['programme_days_present'] !== '1' || !is_array($days) || !isset($days['enabled']) || !is_scalar($days['enabled'])
                || !array_key_exists('days', $days) || !is_string($post['programme_days_hash'] ?? null)
                || !preg_match('~^[a-f0-9]{64}$~D', $post['programme_days_hash'])) throw new InvalidArgumentException('Дни программы получены не полностью. Обновите страницу.');
            $rows = $days['days'] === '' ? [] : $days['days'];
            if (!is_array($rows) || count($rows) > 30) throw new InvalidArgumentException('Некорректный список дней программы.');
            foreach ($rows as $row) {
                if (!is_array($row)) throw new InvalidArgumentException('Некорректная карточка дня.');
                foreach (['title','summary','cover','image1','image2'] as $field) if (!array_key_exists($field,$row) || !is_scalar($row[$field])) throw new InvalidArgumentException('Карточка дня получена не полностью. Сохранённые данные не изменены.');
                if (array_key_exists('image3', $row) && !is_scalar($row['image3'])) throw new InvalidArgumentException('Некорректное третье изображение дня.');
                foreach (array_keys($row) as $field) if (preg_match('~^image[0-9]+$~D', (string) $field) && !in_array($field, ['image1','image2','image3'], true)) throw new InvalidArgumentException('У одного дня может быть не больше трёх подробных изображений.');
            }
        }
        if (isset($post['transfer_fields'])) {
            if (!is_array($post['transfer_fields'])) throw new InvalidArgumentException('Некорректные поля трансфера.');
            foreach ($post['transfer_fields'] as $row) {
                if (!is_array($row)) throw new InvalidArgumentException('Некорректные поля трансфера.');
                foreach ($row as $value) if (!is_scalar($value)) throw new InvalidArgumentException('Некорректные поля трансфера.');
            }
        }
        $_POST = $post;
        return null;
    } catch (InvalidArgumentException $error) {
        return $error->getMessage();
    }
}
