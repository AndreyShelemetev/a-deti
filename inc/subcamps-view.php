<?php
/** Навигация внутри комплекса. Эти страницы не являются карточками общего каталога. */
declare(strict_types=1);
require_once __DIR__ . '/camp-sections.php';

/** Stable CMS keys in the common display order; explicit preferences retain all other keys. */
function at_tour_section_keys(array $keys, array $preferred = []): array
{
    $remaining = [];
    foreach ($keys as $key) {
        if ((is_string($key) || is_int($key)) && (string) $key !== '') $remaining[(string) $key] = true;
    }
    $ordered = [];
    foreach (array_keys(at_camp_section_titles()) as $canonical) {
        foreach ($remaining as $key => $_) {
            if (at_camp_section_key((string) $key) !== $canonical) continue;
            $ordered[] = $key;
            unset($remaining[$key]);
        }
    }
    $ordered = array_merge($ordered, array_keys($remaining));
    $remaining = array_fill_keys($ordered, true);
    $out = [];
    foreach ($preferred as $key) {
        if (!is_string($key) && !is_int($key)) continue;
        $key = (string) $key;
        // An actual key always wins over an alias, including owner-created sections.
        $targets = isset($remaining[$key]) ? [$key] : [];
        if (!$targets && !in_array($key, $ordered, true)) {
            $canonical = at_camp_section_key($key);
            foreach ($remaining as $actual => $_) if (at_camp_section_key((string) $actual) === $canonical) $targets[] = $actual;
        }
        foreach ($targets as $actual) { $out[] = $actual; unset($remaining[$actual]); }
    }
    return array_merge($out, array_keys($remaining));
}

/** Reorder only the container: text, photos, titles, and stable anchors stay unchanged. */
function at_tour_display_section_order(array $tabs, array $preferred = []): array
{
    $out = [];
    $keys = at_tour_section_keys(array_keys($tabs), $preferred);
    // Older editors let owners swap these two visible labels. Keep their bodies
    // attached to the stored keys while placing the location heading first.
    if (!$preferred && isset($tabs['location'], $tabs['residence'])
        && at_camp_section_key('', (string) $tabs['location']['title']) === 'residence'
        && at_camp_section_key('', (string) $tabs['residence']['title']) === 'location') {
        $a = array_search('location', $keys, true); $b = array_search('residence', $keys, true);
        [$keys[$a], $keys[$b]] = [$keys[$b], $keys[$a]];
    }
    foreach ($keys as $key) $out[$key] = $tabs[$key];
    return $out;
}

function at_subcamp_cards(array $parent, array $children, ?int $exclude = null): string
{
    $links = '';
    foreach ($children as $child) {
        if ($exclude !== null && (int) $child['id'] === $exclude) continue;
        $url = '/tour/' . rawurlencode((string) $parent['slug']) . '/' . rawurlencode((string) $child['slug']) . '/';
        $links .= '<a class="tour-subcamp-link" href="' . at_e($url) . '"><span>' . at_e($child['title']) . '</span>' . at_icon('arrow-right', 'ico') . '</a>';
    }
    return $links !== '' ? '<nav class="tour-subcamp-grid" aria-label="Лагеря комплекса">' . $links . '</nav>' : '';
}

/** Все пользовательские подписи привязаны к стабильным ключам, включая стандартные слова-алиасы. */
function at_tour_display_section_titles(array $tabs, array $titles): array
{
    $assigned = [];
    foreach ($titles as $key => $title) {
        if (!isset($tabs[$key]) || !is_string($title) || trim($title) === '') continue;
        $tabs[$key]['title'] = mb_substr(trim($title), 0, 190);
        $assigned[$key] = true;
    }
    foreach ($titles as $key => $title) {
        if (isset($tabs[$key]) || !is_string($title) || trim($title) === '') continue;
        $canonical = at_camp_section_key((string) $key);
        foreach ($tabs as $actual => &$tab) {
            if (!isset($assigned[$actual]) && at_camp_section_key((string) $actual) === $canonical) {
                $tab['title'] = mb_substr(trim($title), 0, 190);
                $assigned[$actual] = true;
            }
        }
        unset($tab);
    }
    return $tabs;
}
