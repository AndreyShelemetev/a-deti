<?php
/** Editable day cards; existing rich text is retained when the display mode changes. */
declare(strict_types=1);

function at_programme_image_url(mixed $value): string
{
    if (!is_string($value)) throw new InvalidArgumentException('Укажите адрес изображения строкой.');
    $url = trim($value);
    if ($url === '') return '';
    if (strlen($url) > 2048 || preg_match('~[\x00-\x20<>"\'\\\\]~', $url)) throw new InvalidArgumentException('Некорректный адрес изображения дня.');
    if (preg_match('~^/(?!/)~', $url)) return $url;
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) throw new InvalidArgumentException('Используйте ссылку http/https или загруженное изображение.');
    return $url;
}

/** @return array{enabled:bool,days:array} */
function at_programme_days_normalize(mixed $input): array
{
    if (!is_array($input)) throw new InvalidArgumentException('Не удалось прочитать дни программы.');
    $flag = $input['enabled'] ?? false;
    if (!in_array($flag, [true, false, 1, 0, '1', '0'], true)) throw new InvalidArgumentException('Выберите формат программы.');
    $enabled = in_array($flag, [true, 1, '1'], true);
    $rows = $input['days'] ?? [];
    if ($rows === '') $rows = [];
    if (!is_array($rows) || count($rows) > 30) throw new InvalidArgumentException('В программе может быть до 30 дней.');
    $days = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Не удалось прочитать карточку дня.');
        $text = static function (mixed $value, int $max): string {
            if (!is_scalar($value)) throw new InvalidArgumentException('Поля дня должны содержать текст.');
            $value = trim(str_replace(["\r\n", "\r"], "\n", strip_tags((string) $value)));
            if (mb_strlen($value) > $max) throw new InvalidArgumentException('Сократите название или план дня.');
            return $value;
        };
        $title = $text($row['title'] ?? '', 160);
        $summary = $text($row['summary'] ?? '', 2000);
        $cover = at_programme_image_url($row['cover'] ?? '');
        foreach (array_keys($row) as $field) {
            if (preg_match('~^image[0-9]+$~D', (string) $field) && !in_array($field, ['image1', 'image2', 'image3'], true)) {
                throw new InvalidArgumentException('У одного дня может быть от одного до трёх подробных изображений.');
            }
        }
        $sources = $row['images'] ?? [$row['image1'] ?? '', $row['image2'] ?? '', $row['image3'] ?? ''];
        if (!is_array($sources) || count($sources) > 3) throw new InvalidArgumentException('У одного дня может быть от одного до трёх подробных изображений.');
        $images = array_values(array_filter(array_map('at_programme_image_url', $sources), static fn(string $url): bool => $url !== ''));
        if ($title === '' && $summary === '' && $cover === '' && !$images) continue;
        if ($enabled && !$images) throw new InvalidArgumentException('Добавьте подробное изображение для каждого дня.');
        $days[] = ['title' => $title ?: (count($days) + 1) . ' день', 'summary' => $summary, 'cover' => $cover ?: ($images[0] ?? ''), 'images' => $images];
    }
    if ($enabled && !$days) throw new InvalidArgumentException('Добавьте хотя бы один день программы.');
    return ['enabled' => $enabled, 'days' => $days];
}

/** Safe redisplay of invalid POST fields; never used for storage or public rendering. */
function at_programme_days_draft(mixed $input): array
{
    $input = is_array($input) ? $input : [];
    $days = [];
    foreach (is_array($input['days'] ?? null) ? array_slice($input['days'], 0, 30) : [] as $row) {
        if (!is_array($row)) continue;
        $str = static fn(mixed $value): string => is_scalar($value) ? mb_substr((string) $value, 0, 6000) : '';
        $days[] = ['title' => $str($row['title'] ?? ''), 'summary' => $str($row['summary'] ?? ''), 'cover' => $str($row['cover'] ?? ''),
            'images' => [$str($row['image1'] ?? ''), $str($row['image2'] ?? ''), $str($row['image3'] ?? '')]];
    }
    return ['enabled' => in_array($input['enabled'] ?? false, [true,1,'1'], true), 'days' => $days];
}

/** Source-specific fallback never rewrites the owner's description or a database row. */
function at_programme_days_default(string $html): array
{
    $none = ['enabled' => false, 'days' => []];
    $path = __DIR__ . '/content/pekin-programme-days.json';
    if (!is_file($path)) return $none;
    $seed = json_decode((string) file_get_contents($path), true);
    if (!is_array($seed) || !isset($seed['sourceImages'], $seed['days'])) return $none;
    preg_match_all('~<img\b[^>]*>~i', $html, $tags);
    if (trim(str_replace($tags[0], '', $html)) !== '') return $none;
    $sources = [];
    foreach ($tags[0] as $tag) {
        if (!preg_match('~\ssrc\s*=\s*([\'"])(.*?)\1~is', $tag, $match)) return $none;
        $sources[] = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $resolved = static fn(string $url): string => function_exists('at_source_media_resolve') ? at_source_media_resolve($url) : $url;
    if (array_map($resolved, $sources) !== array_map($resolved, $seed['sourceImages'])) return $none;
    try { return at_programme_days_normalize(['enabled' => true, 'days' => $seed['days']]); }
    catch (InvalidArgumentException $error) { return $none; }
}

function at_programme_days_config(array $tour, string $html): array
{
    if (isset($tour['_programme_days']) && is_array($tour['_programme_days'])) return $tour['_programme_days'];
    if (!empty($tour['_subcamp'])) return ['enabled' => false, 'days' => []];
    $id = (int) ($tour['id'] ?? 0);
    $raw = $id > 0 && function_exists('at_setting') ? at_setting('tour.programmeDays.' . $id) : '';
    if ($raw !== '') {
        try { return at_programme_days_normalize(json_decode($raw, true, 16, JSON_THROW_ON_ERROR)); }
        catch (JsonException|InvalidArgumentException $error) { return ['enabled' => false, 'days' => []]; }
    }
    return at_programme_days_default($html);
}

function at_programme_days_write(PDO $pdo, int $id, array $config): void
{
    $config = at_programme_days_normalize($config);
    $pdo->prepare('DELETE FROM atour_settings WHERE k=?')->execute(['tour.programmeDays.' . $id]);
    $pdo->prepare('INSERT INTO atour_settings(k,v) VALUES(?,?)')->execute(['tour.programmeDays.' . $id,
        json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
}
