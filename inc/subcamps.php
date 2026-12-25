<?php
/** Nested camps are owned by a tour; they never become rows in the public tour catalog. */
declare(strict_types=1);
require_once __DIR__ . '/tour-map.php';

const ATOUR_SUBCAMP_SECTIONS = ['description' => 'Описание', 'residence' => 'Размещение', 'infrastructure' => 'Инфраструктура', 'programm' => 'Программа'];

function at_subcamps_table_exists(PDO $pdo, string $table): bool
{
    if (!preg_match('~^[a-z_]+$~D', $table)) return false;
    try { $pdo->query('SELECT 1 FROM `' . $table . '` LIMIT 0'); return true; }
    catch (Throwable $e) { return false; }
}

/** Older isolated fixtures intentionally do not install the new table. */
function at_subcamps_available(?PDO $pdo = null): bool
{
    return function_exists('db') && at_subcamps_table_exists($pdo ?? db(), 'tour_subcamps');
}

function at_subcamp_data(array $data): array
{
    $out = [];
    foreach (['short', 'address', 'age_text', 'season_text', 'cover'] as $field) $out[$field] = (string) ($data[$field] ?? '');
    $out['map_url'] = at_tour_map_url_normalize((string) ($data['map_url'] ?? ''));
    if ($out['cover'] !== '' && function_exists('at_img_src')) $out['cover'] = at_img_src($out['cover']);
    $out['seasons'] = is_array($data['seasons'] ?? null) ? implode(',', array_map('strval', $data['seasons'])) : (string) ($data['seasons'] ?? '');
    $out['images'] = [];
    foreach ((array) ($data['images'] ?? []) as $image) {
        if (is_string($image)) $image = ['url' => $image];
        if (is_array($image) && trim((string) ($image['url'] ?? '')) !== '') {
            $url = trim((string) $image['url']);
            $out['images'][] = ['url' => function_exists('at_img_src') ? at_img_src($url) : $url, 'alt' => (string) ($image['alt'] ?? '')];
        }
    }
    $sections = [];
    foreach ((array) ($data['sections'] ?? []) as $section) {
        if (!is_array($section)) continue;
        $key = (string) ($section['skey'] ?? $section['key'] ?? '');
        if (isset(ATOUR_SUBCAMP_SECTIONS[$key])) $sections[$key] = ['skey' => $key, 'title' => (string) ($section['title'] ?? ATOUR_SUBCAMP_SECTIONS[$key]), 'html' => (string) ($section['html'] ?? '')];
    }
    $out['sections'] = [];
    foreach (ATOUR_SUBCAMP_SECTIONS as $key => $title) $out['sections'][] = $sections[$key] ?? ['skey' => $key, 'title' => $title, 'html' => ''];
    $out['section_order'] = array_values(array_unique(array_filter((array) ($data['section_order'] ?? []), static fn($key): bool => is_string($key) && isset(ATOUR_SUBCAMP_SECTIONS[$key]))));
    $out['shift_ids'] = array_values(array_unique(array_filter(array_map('intval', (array) ($data['shift_ids'] ?? [])), static fn(int $id): bool => $id > 0)));
    return $out;
}

function at_subcamp_decode(array $row): array
{
    $data = json_decode((string) ($row['content_json'] ?? ''), true);
    $row['data'] = at_subcamp_data(is_array($data) ? $data : []);
    return $row;
}

function at_subcamps_list(int $tourId, bool $activeOnly = true): array
{
    if ($tourId < 1 || !at_subcamps_available()) return [];
    return array_map('at_subcamp_decode', at_all('SELECT * FROM tour_subcamps WHERE tour_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, id', [$tourId]));
}

function at_subcamp_by_slug(int $tourId, string $slug, bool $activeOnly = true): ?array
{
    if (!at_subcamps_available()) return null;
    $row = at_one('SELECT * FROM tour_subcamps WHERE tour_id = ? AND slug = ?' . ($activeOnly ? ' AND is_active = 1' : ''), [$tourId, $slug]);
    return $row ? at_subcamp_decode($row) : null;
}

function at_subcamp_by_id(int $tourId, int $childId): ?array
{
    if (!at_subcamps_available()) return null;
    $row = at_one('SELECT * FROM tour_subcamps WHERE tour_id = ? AND id = ?', [$tourId, $childId]);
    return $row ? at_subcamp_decode($row) : null;
}

function at_is_tour_group(int $id): bool
{
    return $id > 0 && at_setting('tour.group.' . $id) === '1';
}

/** The synthetic tour retains its real parent's ID so existing bookings stay valid. */
function at_subcamp_tour(array $parent, array $child): array
{
    $data = at_subcamp_data((array) ($child['data'] ?? at_subcamp_decode($child)['data']));
    $tour = $parent;
    $tour['title'] = (string) $child['title'];
    foreach (['short', 'address', 'age_text', 'season_text', 'seasons', 'cover'] as $field) $tour[$field] = $data[$field];
    $tour['map_url'] = $data['map_url'];
    $tour['seasons_list'] = array_values(array_filter(explode(',', $data['seasons'])));
    $tour['banner'] = null;
    $tour['seo_title'] = $tour['title'] . ' — ' . (string) ($parent['title'] ?? '');
    $tour['meta_description'] = $data['short'];
    $tour['meta_keywords'] = '';
    $tour['images'] = $data['images'];
    $tour['sections'] = $data['sections'];
    $ids = array_flip($data['shift_ids']);
    $tour['shifts'] = array_values(array_filter((array) ($parent['shifts'] ?? []), static fn(array $shift): bool => (int) ($shift['tour_id'] ?? $parent['id']) === (int) $parent['id'] && isset($ids[(int) $shift['id']])));
    $prices = array_values(array_filter(array_map(static fn(array $shift): ?int => isset($shift['price']) && $shift['price'] !== '' ? (int) $shift['price'] : null, $tour['shifts']), static fn(?int $price): bool => $price !== null && $price > 0));
    $tour['price_min'] = $prices ? min($prices) : null;
    $tour['price_text'] = null;
    $tour['price_note'] = null;
    $tour['documents'] = [];
    $tour['reviews'] = [];
    $tour['_subcamp'] = $child;
    $tour['_parent_tour'] = $parent;
    $tour['_tour_url'] = '/tour/' . $parent['slug'] . '/' . $child['slug'] . '/';
    return $tour;
}

/** Portable upsert also supports the SQLite data-layer fixtures. */
function at_subcamps_setting(PDO $pdo, string $key, string $value): void
{
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO atour_settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v'
        : 'INSERT INTO atour_settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)';
    $pdo->prepare($sql)->execute([$key, $value]);
}

/** Execute atomically both on its own and inside the parent editor's transaction. */
function at_subcamps_transaction(PDO $pdo, callable $callback): mixed
{
    $nested = $pdo->inTransaction();
    $savepoint = 'at_subcamps_' . bin2hex(random_bytes(5));
    if ($nested) $pdo->exec('SAVEPOINT ' . $savepoint); else $pdo->beginTransaction();
    try {
        $result = $callback();
        if ($nested) $pdo->exec('RELEASE SAVEPOINT ' . $savepoint); else $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($nested) { $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint); $pdo->exec('RELEASE SAVEPOINT ' . $savepoint); }
        elseif ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Update only shifts already owned by this child; omissions remove only its own rows. */
function at_subcamp_save(int $tourId, int $childId, array $row, array $data, array $shifts): int
{
    $pdo = db();
    if (!at_subcamps_available($pdo)) throw new RuntimeException('Таблица вложенных лагерей недоступна.');
    $slug = trim((string) ($row['slug'] ?? ''));
    $title = trim((string) ($row['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 300) throw new InvalidArgumentException('Укажите название лагеря (до 300 символов).');
    if (!preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $slug) || strlen($slug) > 190) throw new InvalidArgumentException('Адрес лагеря должен содержать латинские буквы, цифры и дефисы.');
    if (!at_one('SELECT id FROM tours WHERE id = ?', [$tourId])) throw new InvalidArgumentException('Родительский тур не найден.');
    $data = at_subcamp_data($data);
    $id = at_subcamps_transaction($pdo, static function () use ($pdo, $tourId, $childId, $row, $data, $shifts, $slug, $title): int {
        $existing = $childId > 0 ? at_subcamp_by_id($tourId, $childId) : null;
        if ($childId > 0 && !$existing) throw new InvalidArgumentException('Вложенный лагерь не найден.');
        $owned = array_flip((array) ($existing['data']['shift_ids'] ?? []));
        $otherOwned = [];
        foreach (at_subcamps_list($tourId, false) as $other) if ((int) $other['id'] !== $childId) foreach ($other['data']['shift_ids'] as $shiftId) $otherOwned[$shiftId] = true;
        $kept = [];
        foreach ($shifts as $position => $shift) {
            if (!is_array($shift)) continue;
            $shiftId = (int) ($shift['id'] ?? 0);
            if ($shiftId > 0 && (!isset($owned[$shiftId]) || isset($otherOwned[$shiftId]) || !at_one('SELECT id FROM tour_shifts WHERE id = ? AND tour_id = ?', [$shiftId, $tourId]))) throw new InvalidArgumentException('Нельзя изменить смену другого лагеря.');
            if ($shiftId > 0 && isset($kept[$shiftId])) throw new InvalidArgumentException('Смена указана повторно.');
            $name = trim((string) ($shift['name'] ?? ''));
            if ($name === '') continue;
            $values = [$title, $name, ($shift['start_date'] ?? '') ?: null, ($shift['end_date'] ?? '') ?: null,
                ($shift['price'] ?? '') === '' ? null : (isset($shift['price']) ? (int) $shift['price'] : null), ($shift['price_text'] ?? '') ?: null,
                in_array($shift['availability'] ?? '', ['AVAILABLE', 'FEW', 'SOLD_OUT'], true) ? $shift['availability'] : 'AVAILABLE',
                ($shift['seats_left'] ?? '') === '' ? null : (isset($shift['seats_left']) ? (int) $shift['seats_left'] : null), (int) ($shift['sort_order'] ?? $position)];
            if ($shiftId > 0) $pdo->prepare('UPDATE tour_shifts SET group_name=?,name=?,start_date=?,end_date=?,price=?,price_text=?,availability=?,seats_left=?,sort_order=? WHERE id=? AND tour_id=?')->execute([...$values, $shiftId, $tourId]);
            else {
                $pdo->prepare('INSERT INTO tour_shifts(tour_id,group_name,name,start_date,end_date,price,price_text,availability,seats_left,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$tourId, ...$values]);
                $shiftId = (int) $pdo->lastInsertId();
            }
            $kept[$shiftId] = true;
        }
        foreach ($owned as $shiftId => $_) if (!isset($kept[$shiftId]) && !isset($otherOwned[$shiftId])) $pdo->prepare('DELETE FROM tour_shifts WHERE id=? AND tour_id=?')->execute([$shiftId, $tourId]);
        $data['shift_ids'] = array_keys($kept);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $values = [$slug, $title, !empty($row['is_active']) ? 1 : 0, (int) ($row['sort_order'] ?? 0), $json];
        if ($childId > 0) $pdo->prepare('UPDATE tour_subcamps SET slug=?,title=?,is_active=?,sort_order=?,content_json=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND tour_id=?')->execute([...$values, $childId, $tourId]);
        else {
            $pdo->prepare('INSERT INTO tour_subcamps(tour_id,slug,title,is_active,sort_order,content_json) VALUES(?,?,?,?,?,?)')->execute([$tourId, ...$values]);
            $childId = (int) $pdo->lastInsertId();
        }
        at_subcamps_setting($pdo, 'tour.group.' . $tourId, '1');
        return $childId;
    });
    at_settings(true);
    return $id;
}

function at_subcamps_prune_shift_ids(int $tourId): void
{
    if (!at_subcamps_available()) return;
    $valid = array_flip(array_map('intval', array_column(at_all('SELECT id FROM tour_shifts WHERE tour_id = ?', [$tourId]), 'id')));
    foreach (at_subcamps_list($tourId, false) as $child) {
        $data = $child['data'];
        $ids = array_values(array_filter($data['shift_ids'], static fn(int $id): bool => isset($valid[$id])));
        if ($ids === $data['shift_ids']) continue;
        $data['shift_ids'] = $ids;
        db()->prepare('UPDATE tour_subcamps SET content_json=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND tour_id=?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int) $child['id'], $tourId]);
    }
}

function at_subcamps_delete_for_tour(int $tourId): void
{
    if (at_subcamps_available()) db()->prepare('DELETE FROM tour_subcamps WHERE tour_id=?')->execute([$tourId]);
    db()->prepare('DELETE FROM atour_settings WHERE k=?')->execute(['tour.group.' . $tourId]);
    at_settings(true);
}

/** Called after parent shifts were copied, within the duplicate transaction. */
function at_subcamps_copy(int $from, int $to, bool $nextSeason = false, ?array $shiftMap = null): void
{
    if (!at_subcamps_available()) return;
    $pdo = db();
    if ($shiftMap === null) {
        $old = array_column(at_all('SELECT id FROM tour_shifts WHERE tour_id=? ORDER BY sort_order,id', [$from]), 'id');
        $new = array_column(at_all('SELECT id FROM tour_shifts WHERE tour_id=? ORDER BY sort_order,id', [$to]), 'id');
        $shiftMap = [];
        foreach ($old as $index => $id) if (isset($new[$index])) $shiftMap[(int) $id] = (int) $new[$index];
    }
    $insert = $pdo->prepare('INSERT INTO tour_subcamps(tour_id,slug,title,is_active,sort_order,content_json) VALUES(?,?,?,?,?,?)');
    foreach (at_subcamps_list($from, false) as $child) {
        $data = $child['data'];
        if ($nextSeason) {
            foreach (['short', 'season_text'] as $field) $data[$field] = at_bump_years($data[$field]);
            foreach ($data['sections'] as &$section) $section['html'] = at_bump_years($section['html']);
            unset($section);
        }
        $data['shift_ids'] = array_values(array_filter(array_map(static fn(int $id): int => (int) ($shiftMap[$id] ?? 0), $data['shift_ids'])));
        $insert->execute([$to, $child['slug'], $nextSeason ? at_bump_years((string) $child['title']) : $child['title'], (int) $child['is_active'], (int) $child['sort_order'], json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    }
    if (at_is_tour_group($from)) at_subcamps_setting($pdo, 'tour.group.' . $to, '1');
    at_settings(true);
}

function at_orlyonok_camps(): array
{
    return ['solnechnyy' => 'Солнечный', 'solnechnyy-letniy' => 'Солнечный летний', 'zvezdnyy' => 'Звездный', 'stremitelnyy' => 'Стремительный', 'shtormovoy' => 'Штормовой', 'dozornyy' => 'Дозорный', 'komsomolskiy' => 'Комсомольский', 'olimpiyskiy' => 'Олимпийский', 'olimpiyskaya-derevnya' => 'Олимпийская деревня', 'solnyshko' => 'Солнышко', 'yunarmeyets' => 'Юнармеец'];
}

/** Exact aliases keep the two Solnechny camps, Solnyshko and Olympic Village apart. */
function at_orlyonok_camp_slug(string $label, bool $withinName = false): ?string
{
    $label = mb_strtolower(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $label = str_replace(['ё', 'cолнышко'], ['е', 'солнышко'], $label);
    $label = (string) preg_replace('~\(\s*с\s*7\s*[-–]\s*10\s*лет\s*\)~u', '', $label);
    $label = trim((string) preg_replace('~[^\p{L}\p{N}]+~u', ' ', $label));
    $aliases = ['солнечный летние домики' => 'solnechnyy-letniy', 'солнечный летний' => 'solnechnyy-letniy', 'олимпийская деревня' => 'olimpiyskaya-derevnya', 'комсомольский домики' => 'komsomolskiy'];
    foreach (at_orlyonok_camps() as $slug => $title) $aliases[mb_strtolower($title)] = $slug;
    if (isset($aliases[$label])) return $aliases[$label];
    if (!$withinName) return null;
    foreach ($aliases as $alias => $slug) if (preg_match('~(?<![\p{L}\p{N}])' . preg_quote($alias, '~') . '(?![\p{L}\p{N}])~u', $label)) return $slug;
    return null;
}

function at_subcamps_dom(string $html): DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="subcamp-source">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($previous);
    return $doc;
}

/** Read only photographs explicitly paired with a camp caption in the existing parent. */
function at_orlyonok_photos(array $sections): array
{
    $photos = [];
    foreach ($sections as $section) {
        $doc = at_subcamps_dom((string) ($section['html'] ?? ''));
        $xp = new DOMXPath($doc);
        foreach ($doc->getElementsByTagName('table') as $table) {
            $rows = $xp->query('./tr|./tbody/tr|./thead/tr', $table);
            for ($i = 0; $i + 1 < $rows->length; $i++) {
                $images = $xp->query('./td|./th', $rows->item($i));
                $captions = $xp->query('./td|./th', $rows->item($i + 1));
                if ($images->length !== $captions->length) continue;
                foreach ($images as $index => $cell) {
                    $image = $xp->query('.//img', $cell)->item(0);
                    $slug = at_orlyonok_camp_slug($captions->item($index)->textContent);
                    if ($image instanceof DOMElement && $slug && trim($image->getAttribute('src')) !== '') $photos[$slug][] = ['url' => $image->getAttribute('src'), 'alt' => trim($captions->item($index)->textContent)];
                }
            }
        }
        // The source labels these two adjacent images together, in left-to-right order.
        $root = $doc->getElementById('subcamp-source');
        if (!$root) continue;
        foreach ($root->childNodes as $node) {
            $label = trim((string) preg_replace('~[\s\x{00a0}]+~u', ' ', $node->textContent));
            if (!preg_match('~^["«]?Юнармеец["»]?\s+["«]?Солнышко["»]?$~ui', $label)) continue;
            $next = $node->nextSibling;
            for ($i = 0; $next && $i < 6; $i++, $next = $next->nextSibling) {
                $images = $xp->query('.//img', $next);
                if ($images->length !== 2) continue;
                foreach (['yunarmeyets', 'solnyshko'] as $index => $slug) $photos[$slug][] = ['url' => $images->item($index)->getAttribute('src'), 'alt' => at_orlyonok_camps()[$slug]];
                break;
            }
        }
    }
    foreach ($photos as &$items) {
        $unique = [];
        foreach ($items as $item) $unique[$item['url']] = $item;
        $items = array_values($unique);
    }
    unset($items);
    return $photos;
}

/** Extract existing camp-specific paragraphs; shared/missing descriptions remain empty. */
function at_orlyonok_residence(array $sections): array
{
    $blocks = [];
    foreach ($sections as $section) {
        if (($section['skey'] ?? '') !== 'residence') continue;
        $doc = at_subcamps_dom((string) ($section['html'] ?? ''));
        $current = null;
        foreach ($doc->getElementsByTagName('p') as $paragraph) {
            $text = trim((string) preg_replace('~[\s\x{00a0}]+~u', ' ', $paragraph->textContent));
            if ($text === '') continue;
            $bold = (new DOMXPath($doc))->query('./b|./strong|./span/b|./span/strong', $paragraph)->item(0);
            if ($bold) {
                $label = trim($bold->textContent);
                $candidate = at_orlyonok_camp_slug($label);
                if (preg_match('~^В лагере\s*[«"]Юнармеец[»"]$~u', $label)) $candidate = 'yunarmeyets';
                if ($candidate) {
                    $current = $candidate;
                    // A heading paragraph can also contain the actual description (Solnyshko/Yunarmeyets).
                    $remainder = trim(mb_substr($text, mb_strlen($label)), " \t\n\r\0\x0B:\"«»");
                    if ($remainder !== '') $blocks[$current][] = $doc->saveHTML($paragraph);
                    continue;
                }
                if (str_contains($text, 'Столовая отдельно у каждого лагеря')) { $current = null; continue; }
            }
            if ($current) $blocks[$current][] = $doc->saveHTML($paragraph);
        }
    }
    // The source explicitly separates the cottage and summer-house conditions in these sentences.
    // Copy only the matching sentence, rather than attributing both buildings to both camps.
    if (!empty($blocks['solnechnyy'])) {
        $text = implode(' ', array_map('strip_tags', $blocks['solnechnyy']));
        $sentences = preg_split('~(?<=[.!?])\s+~u', trim((string) preg_replace('~\s+~u', ' ', $text))) ?: [];
        $cottage = $summer = [];
        foreach ($sentences as $sentence) {
            if (preg_match('~^В круглогодичных коттеджах~u', $sentence)) $cottage[] = '<p>' . htmlspecialchars($sentence, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
            if (preg_match('~^Что касается летних домиков~u', $sentence)) $summer[] = '<p>' . htmlspecialchars($sentence, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }
        $blocks['solnechnyy'] = $cottage;
        $blocks['solnechnyy-letniy'] = $summer;
    }
    return $blocks;
}

function at_orlyonok_internal_hosts(): array
{
    $hosts = ['a-tur.gdesite.ru', 'a-tur.t.gdesite.ru'];
    $current = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($current !== '') $hosts[] = (string) preg_replace('~:\d+$~', '', $current);
    return $hosts;
}

/** Only aliases belonging to this local tour can extend the one-time rewrite. */
function at_orlyonok_alias_slugs(PDO $pdo): array
{
    $known = ['vdts-orlyenok' => true, 'vdts-orlyenok-leto-2026-god' => true, 'vserossiyskiy-detskiy-tsentr-orlenok' => true];
    if (!at_subcamps_table_exists($pdo, 'redirects')) return array_keys($known);
    $slug = static function (string $url): ?string {
        $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = parse_url($url);
        if (!is_array($parts) || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))) return null;
        if (isset($parts['host']) && !in_array(strtolower($parts['host']), at_orlyonok_internal_hosts(), true)) return null;
        return preg_match('~^/tour/([a-z0-9]+(?:-[a-z0-9]+)*)/?$~D', (string) ($parts['path'] ?? ''), $match) ? $match[1] : null;
    };
    $redirects = $pdo->query('SELECT from_path,to_path FROM redirects')->fetchAll(PDO::FETCH_ASSOC);
    do {
        $changed = false;
        foreach ($redirects as $redirect) {
            $from = (string) $redirect['from_path'];
            if (!str_starts_with($from, '/') || str_starts_with($from, '//')) continue;
            $fromSlug = $slug($from); $toSlug = $slug((string) $redirect['to_path']);
            if ($fromSlug && $toSlug && isset($known[$toSlug]) && !isset($known[$fromSlug])) { $known[$fromSlug] = true; $changed = true; }
        }
    } while ($changed);
    return array_keys($known);
}

/** Change local URL references only; labels, prose and external source URLs survive. */
function at_orlyonok_short_links(string $value, array $aliasSlugs = []): string
{
    $hosts = at_orlyonok_internal_hosts();
    $aliasSlugs = array_values(array_unique(array_filter(array_merge(['vdts-orlyenok-leto-2026-god', 'vserossiyskiy-detskiy-tsentr-orlenok'], $aliasSlugs), static fn(string $slug): bool => $slug !== 'vdts-orlyenok')));
    $replace = static function (array $match) use ($hosts): string {
        $prefix = (string) ($match[1] ?? '');
        if ($prefix !== '') {
            $host = parse_url(str_starts_with($prefix, '//') ? 'https:' . $prefix : $prefix, PHP_URL_HOST);
            if (!in_array(strtolower((string) $host), $hosts, true)) return $match[0];
        }
        return $prefix . '/tour/vdts-orlyenok';
    };
    $pattern = '~((?:https?:)?//[^/\s"\'<>]+)?/tour/(?:' . implode('|', array_map(static fn(string $slug): string => preg_quote($slug, '~'), $aliasSlugs)) . ')(?=/|[?\#\s"\'<>]|$)~i';
    $value = (string) preg_replace_callback($pattern, $replace, $value);
    // Edit only changed JSON string tokens, retaining every other byte of the saved menu.
    if (str_contains($value, '\\/tour\\/')) {
        $value = (string) preg_replace_callback('~"(?:[^"\\\\]|\\\\.)*"~s', static function (array $match) use ($aliasSlugs): string {
            $decoded = json_decode($match[0], true);
            if (!is_string($decoded)) return $match[0];
            $updated = at_orlyonok_short_links($decoded, $aliasSlugs);
            return $updated === $decoded ? $match[0] : (string) json_encode($updated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, $value);
    }
    return $value;
}

function at_orlyonok_rewrite_references(PDO $pdo): void
{
    $aliasSlugs = at_orlyonok_alias_slugs($pdo);
    $fields = ['slides' => ['id', ['href']], 'atour_settings' => ['k', ['v']], 'tour_sections' => ['id', ['html']], 'pages' => ['id', ['html']], 'posts' => ['id', ['html', 'excerpt']], 'catalog_pages' => ['id', ['seo_text']], 'redirects' => ['id', ['to_path']], 'seo_meta' => ['page_key', ['page_key', 'canonical']], 'atour_seo_sync' => ['page_key', ['page_key']]];
    foreach ($fields as $table => [$key, $columns]) {
        if (!at_subcamps_table_exists($pdo, $table)) continue;
        $rows = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $changes = [];
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) continue;
                $old = (string) ($row[$column] ?? '');
                $new = at_orlyonok_short_links($old, $aliasSlugs);
                if ($column === 'page_key') $new = (string) preg_replace('~^tour-vdts-orlyenok-leto-2026-god(?=-|$)~', 'tour-vdts-orlyenok', $new);
                if ($new === $old) continue;
                // Existing short-path SEO values have priority over the obsolete key.
                if ($column === $key) {
                    $exists = $pdo->prepare('SELECT 1 FROM `' . $table . '` WHERE `' . $key . '`=?'); $exists->execute([$new]);
                    if ($exists->fetchColumn()) continue;
                }
                $changes[$column] = $new;
            }
            if ($changes) $pdo->prepare('UPDATE `' . $table . '` SET ' . implode(',', array_map(static fn(string $column): string => '`' . $column . '`=?', array_keys($changes))) . ' WHERE `' . $key . '`=?')->execute([...array_values($changes), $row[$key]]);
        }
    }
}

/** Старый адрес баннера раньше вёл в каталог; у всех известных адресов теперь один тур. */
function at_orlyonok_redirects_bootstrap(PDO $pdo): void
{
    if (!at_subcamps_table_exists($pdo, 'redirects')) return;
    $setting = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
    $setting->execute(['orlyonok.urls.v1']);
    if ($setting->fetchColumn() === '1') return;
    $parent = $pdo->query("SELECT id FROM tours WHERE slug='vdts-orlyenok'")->fetchColumn();
    if (!$parent) return;
    $setting->execute(['tour.group.' . (int) $parent]);
    if ($setting->fetchColumn() !== '1') return;
    at_subcamps_transaction($pdo, static function () use ($pdo, $parent): void {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $lock = $pdo->prepare('SELECT id FROM tours WHERE id=? FOR UPDATE'); $lock->execute([(int) $parent]);
            $check = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?'); $check->execute(['orlyonok.urls.v1']);
            if ($check->fetchColumn() === '1') return;
        }
        foreach (at_orlyonok_alias_slugs($pdo) as $slug) {
            if ($slug === 'vdts-orlyenok') continue;
            $path = '/tour/' . $slug . '/';
            $find = $pdo->prepare('SELECT id FROM redirects WHERE from_path IN (?,?)'); $find->execute([$path, rtrim($path, '/')]);
            if ($find->fetchColumn()) $pdo->prepare('UPDATE redirects SET to_path=?,status_code=301 WHERE from_path IN (?,?)')->execute(['/tour/vdts-orlyenok/', $path, rtrim($path, '/')]);
            else $pdo->prepare('INSERT INTO redirects(from_path,to_path,status_code) VALUES(?,?,301)')->execute([$path, '/tour/vdts-orlyenok/']);
        }
        at_subcamps_setting($pdo, 'orlyonok.urls.v1', '1');
    });
}

/** One-time migration of the saved Orlyonok source; all parent data and shift IDs survive. */
function at_orlyonok_subcamps_bootstrap(PDO $pdo): void
{
    if (!at_subcamps_available($pdo) || !at_subcamps_table_exists($pdo, 'tours') || !at_subcamps_table_exists($pdo, 'atour_settings')) return;
    $marker = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
    $marker->execute(['orlyonok.subcamps.v1']);
    if ($marker->fetchColumn() === '1') { at_orlyonok_redirects_bootstrap($pdo); return; }
    $find = $pdo->prepare("SELECT * FROM tours WHERE slug IN ('vdts-orlyenok', 'vdts-orlyenok-leto-2026-god') ORDER BY id");
    $find->execute(); $parents = $find->fetchAll(PDO::FETCH_ASSOC);
    // A separately owned short slug is a collision, not permission to migrate that tour.
    if (count($parents) !== 1) return;
    $parent = $parents[0];
    at_subcamps_transaction($pdo, static function () use ($pdo, $parent): void {
        $id = (int) $parent['id'];
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $lock = $pdo->prepare('SELECT id FROM tours WHERE id=? FOR UPDATE'); $lock->execute([$id]);
            $check = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?'); $check->execute(['orlyonok.subcamps.v1']);
            if ($check->fetchColumn() === '1') return;
        }
        if ($parent['slug'] !== 'vdts-orlyenok') $pdo->prepare('UPDATE tours SET slug=? WHERE id=?')->execute(['vdts-orlyenok', $id]);
        at_orlyonok_rewrite_references($pdo);
        if (at_subcamps_table_exists($pdo, 'redirects')) {
            $old = '/tour/vdts-orlyenok-leto-2026-god/'; $new = '/tour/vdts-orlyenok/';
            $exists = $pdo->prepare('SELECT id FROM redirects WHERE from_path IN (?,?)'); $exists->execute([$old, rtrim($old, '/')]);
            if ($exists->fetchColumn()) $pdo->prepare('UPDATE redirects SET to_path=?,status_code=301 WHERE from_path IN (?,?)')->execute([$new, $old, rtrim($old, '/')]);
            else $pdo->prepare('INSERT INTO redirects(from_path,to_path,status_code) VALUES(?,?,301)')->execute([$old, $new]);
        }
        if (at_subcamps_table_exists($pdo, 'tour_sections')) $pdo->prepare('UPDATE tour_sections SET title=? WHERE tour_id=? AND skey=?')->execute(['Описание лагерей', $id, 'residence']);
        $titles = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?'); $titles->execute(['tour.sectionTitles.' . $id]);
        $savedTitles = $titles->fetchColumn();
        if ($savedTitles !== false) {
            $titleMap = json_decode((string) $savedTitles, true);
            if (is_array($titleMap)) {
                $titleMap['residence'] = 'Описание лагерей';
                at_subcamps_setting($pdo, 'tour.sectionTitles.' . $id, json_encode($titleMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }
        }
        $sections = at_subcamps_table_exists($pdo, 'tour_sections') ? at_all('SELECT * FROM tour_sections WHERE tour_id=? ORDER BY sort_order,id', [$id]) : [];
        $shifts = at_subcamps_table_exists($pdo, 'tour_shifts') ? at_all('SELECT * FROM tour_shifts WHERE tour_id=? ORDER BY sort_order,id', [$id]) : [];
        $photos = at_orlyonok_photos($sections);
        $residence = at_orlyonok_residence($sections);
        $program = '';
        require_once __DIR__ . '/camp-sections.php';
        foreach (at_camp_order_sections($sections) as $section) if ($section['skey'] === 'programm' && !at_orlyonok_camp_slug(strip_tags($section['html']), true)) $program .= $section['html'];
        $insert = $pdo->prepare('INSERT INTO tour_subcamps(tour_id,slug,title,is_active,sort_order,content_json) VALUES(?,?,?,1,?,?)');
        $position = 0;
        foreach (at_orlyonok_camps() as $slug => $title) {
            if (at_subcamp_by_slug($id, $slug, false)) { $position++; continue; }
            $paragraphs = $residence[$slug] ?? [];
            $description = (string) ($paragraphs[0] ?? '');
            $specificResidence = count($paragraphs) > 1 ? implode("\n", array_slice($paragraphs, 1)) : $description;
            $data = at_subcamp_data(['short' => trim((string) preg_replace('~\s+~u', ' ', strip_tags($description))), 'address' => (string) ($parent['address'] ?? ''),
                'age_text' => $slug === 'solnyshko' && str_contains(strip_tags(implode(' ', $paragraphs)), '7-10') ? '7–10 лет' : (string) ($parent['age_text'] ?? ''),
                'season_text' => (string) ($parent['season_text'] ?? ''), 'seasons' => (string) ($parent['seasons'] ?? ''), 'images' => $photos[$slug] ?? [], 'cover' => (string) ($photos[$slug][0]['url'] ?? ''),
                'sections' => [['skey' => 'description', 'html' => $description], ['skey' => 'residence', 'html' => $specificResidence], ['skey' => 'programm', 'html' => $program]],
                'shift_ids' => array_map(static fn(array $shift): int => (int) $shift['id'], array_values(array_filter($shifts, static function (array $shift) use ($slug): bool {
                    $group = trim((string) ($shift['group_name'] ?? ''));
                    return at_orlyonok_camp_slug($group) === $slug || ($group === '' && at_orlyonok_camp_slug((string) $shift['name'], true) === $slug);
                })))]);
            $insert->execute([$id, $slug, $title, $position++, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }
        at_subcamps_setting($pdo, 'tour.group.' . $id, '1');
        at_subcamps_setting($pdo, 'orlyonok.subcamps.v1', '1');
    });
    at_orlyonok_redirects_bootstrap($pdo);
    at_settings(true);
}
