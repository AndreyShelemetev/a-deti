<?php
/** The general gallery keeps tour photos separate from programme-day presentation slides. */
declare(strict_types=1);

function at_tour_gallery_images(array $tour, array $programme): array
{
    $images = []; $seen = [];
    $add = static function (mixed $url, mixed $alt = '') use (&$images, &$seen, $tour): void {
        if (!is_string($url) || trim($url) === '' || !preg_match('~^(?:/(?!/)|https?://)~i', $url)) return;
        $url = trim($url);
        $resolved = at_img_src($url);
        if (isset($seen[$resolved])) return;
        $seen[$resolved] = true;
        $images[] = ['url' => $url, 'alt' => is_string($alt) && $alt !== '' ? $alt : (string) ($tour['title'] ?? '')];
    };
    $add($tour['cover'] ?? '');
    foreach ($tour['images'] ?? [] as $image) $add($image['url'] ?? '', $image['alt'] ?? '');
    foreach ($tour['sections'] ?? [] as $section) {
        $key = at_camp_section_key((string) ($section['skey'] ?? ''));
        if (!at_tour_illustrated_section($key)) continue;
        if ($key === 'programm' && !empty($programme['enabled'])) continue;
        $document = at_camp_dom((string) ($section['html'] ?? ''));
        foreach ($document->getElementsByTagName('img') as $image) $add($image->getAttribute('src'), $image->getAttribute('alt'));
    }
    // Detail slides belong to the day dialog. A missing cover is normalized to
    // the first detail slide, so do not re-add such slides through day covers.
    if (!empty($programme['enabled'])) {
        $detailImages = [];
        foreach ($programme['days'] ?? [] as $day) foreach ($day['images'] ?? [] as $src) {
            if (is_string($src) && trim($src) !== '') $detailImages[at_img_src(trim($src))] = true;
        }
        foreach ($programme['days'] ?? [] as $day) {
            $cover = is_string($day['cover'] ?? null) ? trim($day['cover']) : '';
            if ($cover !== '' && !isset($detailImages[at_img_src($cover)])) $add($cover, $day['title'] ?? '');
        }
    }
    return $images ?: [['url' => '', 'alt' => (string) ($tour['title'] ?? '')]];
}
