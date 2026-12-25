<?php
/** Карточка тура /tour/<slug>/: галерея, смены и цены, вкладки, документы, отзывы, похожие. */
declare(strict_types=1);

/** @var string $slug */
require_once dirname(__DIR__) . '/programme-days.php';
$subcampSlug = (string) ($subcampSlug ?? '');
$tour = at_tour_by_slug($slug);
if ($tour === null) {
    $redir = $subcampSlug === '' ? at_redirect_lookup('/tour/' . $slug . '/') : null;
    if ($redir !== null) {
        at_redirect((string) $redir['to_path'], 301);
    }
    require __DIR__ . '/notfound.php';
    return;
}
require_once dirname(__DIR__) . '/subcamps-view.php';
$groupParent = $tour;
$groupChildren = function_exists('at_subcamps_list') ? at_subcamps_list((int) $tour['id']) : [];
$isTourGroup = function_exists('at_is_tour_group') && at_is_tour_group((int) $tour['id']);
$isSubcampPage = $subcampSlug !== '';
if ($isSubcampPage) {
    $child = $isTourGroup ? at_subcamp_by_slug((int) $tour['id'], $subcampSlug) : null;
    if ($child === null) { require __DIR__ . '/notfound.php'; return; }
    $tour = at_subcamp_tour($tour, $child);
    $isTourGroup = false;
}
$tourUrl = (string) ($tour['_tour_url'] ?? ('/tour/' . $tour['slug'] . '/'));
$related = ($isTourGroup || $isSubcampPage) ? [] : at_related_tours($tour);
$rb = at_reviews_data();
$s = at_settings();
$tourYear = at_tour_year($tour['season_text'] ?? null, $tour['title'] ?? null);
// Resolve only the legacy placeholder; explicit years and stored CMS content stay intact.
foreach ($tour['sections'] as &$section) $section['html'] = at_year((string) $section['html'], $tourYear);
unset($section);
$programmeHtml = '';
foreach ($tour['sections'] as $section) if (in_array($section['skey'], ['programm', 'program'], true)) { $programmeHtml = (string) $section['html']; break; }
$programmeConfig = at_programme_days_config($tour, $programmeHtml);
require_once dirname(__DIR__) . '/tour-gallery.php';
$images = at_tour_gallery_images($tour, $programmeConfig);
$offers = [];
foreach ($isTourGroup ? [] : $tour['shifts'] as $sh) {
    if (!empty($sh['price'])) {
        $offer = ['@type' => 'Offer', 'name' => $sh['name'], 'price' => (int) $sh['price'], 'priceCurrency' => 'RUB', 'availability' => 'https://schema.org/InStock', 'url' => at_abs($tourUrl)];
        if (!empty($sh['start_date'])) {
            $offer['validFrom'] = at_iso($sh['start_date']);
        }
        $offers[] = $offer;
    }
}
$productLd = [
    '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $tour['title'], 'description' => (string) $tour['short'],
    'image' => array_map(static fn(array $i): string => at_abs(at_img_src($i['url'])), array_slice(array_filter($images, static fn(array $i): bool => $i['url'] !== ''), 0, 6)),
    'brand' => ['@type' => 'Organization', 'name' => ATOUR_SITE_NAME],
];
if ($offers) {
    $productLd['offers'] = count($offers) === 1 ? $offers[0]
        : ['@type' => 'AggregateOffer', 'lowPrice' => (int) ($tour['price_min'] ?? 0), 'priceCurrency' => 'RUB', 'offerCount' => count($offers), 'offers' => $offers];
}
// Единый макет используется для всех типов тура; содержимое экскурсий сохраняет интерактивные блоки.
$hasBanner = trim((string) ($tour['banner'] ?? '')) !== '';
if ($hasBanner) require __DIR__ . '/tour-content.php';
at_page_start([
    'bodyClass'   => 'page-tour page-tour-modern' . ($isTourGroup ? ' page-tour-group' : '') . ($isSubcampPage ? ' page-tour-subcamp' : ''),
    'key'         => 'tour-' . $slug . ($isSubcampPage ? '-' . $subcampSlug : ''),
    'title'       => at_year((string) $tour['seo_title'], $tourYear) ?: $tour['title'],
    'description' => at_year((string) ($tour['meta_description'] ?: ($tour['short'] ?: $tour['title'] . ': описание программы, смены и цены, документы, отзывы. Бронирование у туроператора А-тур.')), $tourYear),
    'keywords'    => (string) $tour['meta_keywords'],
    'canonical'   => $tourUrl,
    'image'       => (string) ($tour['cover'] ?? ''),
    'jsonld'      => [$productLd],
]);
$typeLabel = ATOUR_TOUR_TYPES[$tour['type']] ?? $tour['type'];
$typeHref = ATOUR_TYPE_PATHS[$tour['type']] ?? '/tour/';
$tabs = [];
foreach ($tour['sections'] as $sec) {
    if ($isTourGroup && $sec['skey'] === 'payment_smeny') continue;
    $tabs[$sec['skey']] = ['title' => $sec['title'], 'html' => $hasBanner ? $sectionBody((string) $sec['skey'], $sec) : at_rich((string) $sec['html'])];
}
if ($isTourGroup) $tabs['residence'] = ['title' => 'Описание лагерей', 'html' => at_subcamp_cards($groupParent, $groupChildren)];
if (!$hasBanner && $tour['documents']) {
    $docs = '<ul class="docs-list">';
    foreach ($tour['documents'] as $d) {
        $docs .= '<li><a href="' . at_e($d['url']) . '" target="_blank" rel="noopener">' . at_icon('file-down', 'ic') . at_e($d['label']) . '</a></li>';
    }
    $docs .= '</ul>';
    if (isset($tabs['for_parents'])) {
        $tabs['for_parents']['html'] .= $docs;
    } else {
        $tabs['docs'] = ['title' => 'Документы', 'html' => $docs];
    }
}
// У всех лагерей один порядок разделов, независимо от структуры текста в CMS.
if (($tour['type'] ?? '') === 'CAMP') {
    $sectionsForDisplay = [];
    foreach ($tabs as $key => $tab) $sectionsForDisplay[] = ['skey' => $key] + $tab;
    $tabs = [];
    foreach (at_camp_order_sections($sectionsForDisplay) as $section) {
        $tabs[$section['skey']] = ['title' => $section['title'], 'html' => $section['html']];
    }
}
// Document cards share a layout; every tour keeps its own text and download links.
// Старое описание может содержать встроенный раздел «Размещение»; после разбора
// он также заменяется навигацией комплекса, а исходный HTML остаётся в CMS.
if ($isTourGroup) {
    $tabs['residence'] = ['title' => 'Описание лагерей', 'html' => at_subcamp_cards($groupParent, $groupChildren)];
    unset($tabs['residence_details'], $tabs['payment_smeny']);
}
$tabs = $isSubcampPage ? $tabs : at_tour_service_tabs($tabs, (string)($tour['type'] ?? ''));
if (!$isTourGroup && !$isSubcampPage) {
    $reviewsForTab = array_slice(array_merge($tour['reviews'], $rb['reviews']), 0, 6);
    $tabs['reviews'] = ['title' => 'Отзывы', 'html' => at_reviews_block($rb['platforms'], $reviewsForTab, '', (int) $tour['id'], true)];
}
if ($isSubcampPage) {
    $ownTitles = [];
    foreach ($tour['sections'] as $section) $ownTitles[$section['skey']] = $section['title'];
    $tabs = array_intersect_key($tabs, array_flip(array_keys(ATOUR_SUBCAMP_SECTIONS)));
    $tabs = at_tour_display_section_titles($tabs, $ownTitles);
    $preferredOrder = $tour['_subcamp']['data']['section_order'] ?? [];
} else {
    $savedTitles = json_decode(at_setting('tour.sectionTitles.' . (int) $tour['id'], '{}'), true);
    if ($isTourGroup) $tabs['residence']['title'] = 'Описание лагерей';
    $tabs = at_tour_display_section_titles($tabs, is_array($savedTitles) ? $savedTitles : []);
    $preferredOrder = json_decode(at_setting('tour.sectionOrder.' . (int) $tour['id'], '[]'), true);
}
$programmeKey = isset($tabs['programm']) ? 'programm' : (isset($tabs['program']) ? 'program' : 'programm');
if ($programmeConfig['enabled'] && !isset($tabs[$programmeKey])) $tabs[$programmeKey] = ['title' => (string) ($savedTitles[$programmeKey] ?? 'Программа'), 'html' => ''];
$tabs = at_tour_display_section_order($tabs, is_array($preferredOrder) ? $preferredOrder : []);
require __DIR__ . '/tour-design.php';
at_page_end();
