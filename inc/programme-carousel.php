<?php
/** A horizontal day plan with presentation slides scoped to the selected day. */
declare(strict_types=1);

/** Resolve only image links that remain safe as both image sources and ordinary links. */
function at_programme_carousel_src(mixed $value): string
{
    if (!is_string($value)) return '';
    $value = trim($value);
    if ($value === '' || preg_match('~[\x00-\x20\\\\]~', $value) || !preg_match('~^(?:/(?!/)|https?://)~i', $value)) return '';
    $src = at_img_src($value);
    return is_string($src) && preg_match('~^(?:/(?!/)|https?://)~i', $src) && !preg_match('~[\x00-\x20\\\\]~', $src) ? $src : '';
}

/** @param array<int,array{title:string,summary:string,cover:string,images:array}> $days */
function at_programme_carousel_html(array $days, string $id): string
{
    if (!$days) return '';
    $id = 'at-programme-' . (preg_replace('~[^a-zA-Z0-9_-]+~', '-', $id) ?: 'days');
    $slides = [];
    $cards = '';
    foreach (array_values($days) as $index => $day) {
        if (!is_array($day)) continue;
        $title = is_string($day['title'] ?? null) ? trim($day['title']) : '';
        $title = $title !== '' ? $title : ($index + 1) . ' день';
        $summary = is_string($day['summary'] ?? null) ? trim($day['summary']) : '';
        $images = [];
        foreach (array_slice(is_array($day['images'] ?? null) ? $day['images'] : [], 0, 3) as $image) {
            $src = at_programme_carousel_src($image);
            if ($src !== '') $images[] = $src;
        }
        $cover = at_programme_carousel_src($day['cover'] ?? '') ?: ($images[0] ?? '');
        $dayIndex = count($slides);
        $slides[] = ['title' => $title, 'images' => $images];
        $cards .= '<li class="at-programme__card">';
        if ($cover !== '') $cards .= '<img class="at-programme__cover" src="' . at_e($cover) . '" alt="" loading="lazy" decoding="async" aria-hidden="true">';
        $cards .= '<div class="at-programme__content"><h3 class="at-programme__day">' . at_e($title) . '</h3>';
        $items = array_values(array_filter(array_map('trim', preg_split('~\R~u', $summary) ?: []), static fn(string $line): bool => $line !== ''));
        if ($items) {
            $cards .= '<ul class="at-programme__plan">';
            foreach ($items as $item) $cards .= '<li>' . at_e($item) . '</li>';
            $cards .= '</ul>';
        }
        if ($images) {
            $cards .= '<a class="at-programme__details" href="' . at_e($images[0]) . '" target="_blank" rel="noopener" data-programme-day="' . $dayIndex . '" aria-label="Подробнее: ' . at_e($title) . '">Подробнее ' . at_icon('arrow-right') . '</a>';
        }
        $cards .= '</div></li>';
    }
    if (!$slides) return '';
    $count = count($slides);
    $noun = $count % 10 === 1 && $count % 100 !== 11 ? 'день' : ($count % 10 >= 2 && $count % 10 <= 4 && ($count % 100 < 12 || $count % 100 > 14) ? 'дня' : 'дней');
    $json = json_encode($slides, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    return '<div class="at-programme" id="' . at_e($id) . '" data-programme-carousel>'
        . '<div class="at-programme__header"><p class="at-programme__hint">' . $count . ' ' . $noun . ' путешествия</p><div class="at-programme__arrows" data-programme-controls hidden>'
        . '<button type="button" class="at-programme__arrow" data-programme-prev aria-label="Предыдущие дни" aria-controls="' . at_e($id) . '-track">' . at_icon('chevron-left') . '</button>'
        . '<button type="button" class="at-programme__arrow" data-programme-next aria-label="Следующие дни" aria-controls="' . at_e($id) . '-track">' . at_icon('chevron-right') . '</button></div></div>'
        . '<ol class="at-programme__track" id="' . at_e($id) . '-track" data-programme-track tabindex="0" aria-label="Дни программы, горизонтальная прокрутка">' . $cards . '</ol>'
        . '<dialog class="at-programme-dialog" data-programme-dialog aria-labelledby="' . at_e($id) . '-title">'
        . '<div class="at-programme-dialog__header"><h3 id="' . at_e($id) . '-title" class="at-programme-dialog__title" data-programme-title>Программа дня</h3>'
        . '<button type="button" class="at-programme-dialog__close" data-programme-close aria-label="Закрыть программу">' . at_icon('x') . '</button></div>'
        . '<div class="at-programme-dialog__stage"><img class="at-programme-dialog__image" data-programme-image alt="" decoding="async"></div>'
        . '<div class="at-programme-dialog__footer"><div class="at-programme-dialog__navigation" data-programme-image-controls>'
        . '<button type="button" class="at-programme-dialog__arrow" data-programme-image-prev aria-label="Предыдущее изображение">' . at_icon('chevron-left') . '</button>'
        . '<p class="at-programme-dialog__count" data-programme-count role="status" aria-live="polite" aria-atomic="true"></p>'
        . '<button type="button" class="at-programme-dialog__arrow" data-programme-image-next aria-label="Следующее изображение">' . at_icon('chevron-right') . '</button></div>'
        . '<a class="at-programme-dialog__original" data-programme-original target="_blank" rel="noopener">Открыть оригинал ↗</a></div></dialog>'
        . '<script type="application/json" data-programme-data>' . $json . '</script></div>';
}
